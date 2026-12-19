<?php

namespace App\Models;

use App\Enums\Role;
use App\Support\ClientWhatsApp;
use App\Support\Notify;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * "Ask for reshoot": the Video Editor tells the Customer why their video cannot be used. The task waits (not late,
 * no reminders) until a new video is under the post, the request is cancelled, or the Reel is uploaded anyway.
 */
class Reshoot extends Model
{
    public const REASONS = [
        'sound' => 'Sound is not clear',
        'shaky' => 'Video is shaky',
        'dark' => 'Too dark',
        'blur' => 'Video is blurred',
        'orientation' => 'Wrong side (shoot with the phone upright)',
        'incomplete' => 'Video is not complete',
        'other' => 'Other',
    ];

    /** After the new video the editor has at least this many days */
    public const EDIT_DAYS = 2;

    protected $fillable = ['calendar_item_id', 'requested_by', 'reason', 'note', 'old_asset_ids', 'done_at', 'cancelled_at'];

    protected function casts(): array
    {
        return ['old_asset_ids' => 'array', 'done_at' => 'datetime', 'cancelled_at' => 'datetime'];
    }

    public function scopeOpen(Builder $query): void
    {
        $query->whereNull('done_at')->whereNull('cancelled_at');
    }

    /** "Sound is not clear: no voice after 0:15" ("Other" = only the note) */
    public function why(): string
    {
        return ($this->reason === 'other' ? '' : (self::REASONS[$this->reason] ?? $this->reason).': ').$this->note;
    }

    public static function ask(Task $task, User $by, string $reason, string $note): self
    {
        $item = $task->item;
        $reshoot = DB::transaction(function () use ($task, $item, $by, $reason, $note) {
            $task->forceFill(['waiting_since' => now()])->save();

            return static::create(['calendar_item_id' => $item->id, 'requested_by' => $by->id, 'reason' => $reason, 'note' => $note,
                'old_asset_ids' => $item->assets()->pluck('id')->all()]);
        });

        $client = $item->calendar->client;
        $date = $item->post_date->format('d M');
        Notify::send(self::customers($item), 'Please shoot your video again', "Reel of $date. ".$reshoot->why()."\nPlease upload the new video in the app.", route('dashboard'));
        Notify::send(self::planners($item), 'Reshoot asked from '.$client->name, $by->name." · reel of $date. ".$reshoot->why()
            .(self::customers($item)->contains('is_active', true) ? '' : "\nThis client has no active app login: please tell them yourself."), route('tasks.show', $task), false);
        ClientWhatsApp::reshoot($reshoot);

        return $reshoot;
    }

    /** Files came under this post: a new video ends the open request. True = it did (and the team was told). */
    public static function received(CalendarItem $item): bool
    {
        $reshoot = $item->reshoots()->open()->latest('id')->first();
        if (! $reshoot || ! $item->assets()->whereNotIn('id', $reshoot->old_asset_ids)->where('mime', 'like', 'video/%')->exists()) {
            return false;
        }
        $reshoot->update(['done_at' => now()]);
        $task = $item->task;
        $deadline = $task->deadline->copy()->max(today()->addDays(self::EDIT_DAYS));
        $task->forceFill(['waiting_since' => null, 'deadline' => $deadline])->save();

        $what = $item->calendar->client->name.' · reel of '.$item->post_date->format('d M').' · deadline '.$deadline->format('d M');
        Notify::send([$task->assignee], 'New video after the reshoot', $what, route('tasks.show', $task));
        $late = $item->post_date->lte($deadline);
        Notify::send(self::planners($item)->reject(fn (User $u) => $u->id === $task->assigned_to), $late ? 'New video came late: check the post date' : 'New video after the reshoot',
            $what.($late ? '. The post date may be missed.' : ''), route('tasks.show', $task), $late);

        return true;
    }

    /** Asked by mistake, or the Reel was made with the old video after all */
    public static function cancel(Task $task): void
    {
        $open = $task->item->reshoots()->open();
        if (! (clone $open)->exists()) {
            return;
        }
        $open->update(['cancelled_at' => now()]);
        $task->forceFill(['waiting_since' => null])->save();
        Notify::send(self::customers($task->item), 'No new video needed', 'Reel of '.$task->item->post_date->format('d M').': you do not have to shoot the video again.', route('dashboard'));
    }

    private static function customers(CalendarItem $item)
    {
        return User::where('role', Role::Client)->where('client_id', $item->calendar->client_id)->get();
    }

    private static function planners(CalendarItem $item)
    {
        return Notify::brandManagers($item->calendar->client_id)->push($item->calendar->creator)->filter()->unique('id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(CalendarItem::class, 'calendar_item_id');
    }
}
