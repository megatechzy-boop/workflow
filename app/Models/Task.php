<?php

namespace App\Models;

use App\Support\Notify;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class Task extends Model
{
    protected $fillable = ['assigned_to', 'assigned_by', 'deadline', 'status', 'submitted_at'];

    protected $attributes = ['status' => 'pending'];

    protected function casts(): array
    {
        return ['deadline' => 'date', 'submitted_at' => 'datetime', 'reminded_on' => 'date', 'waiting_since' => 'datetime'];
    }

    /** Auto deadline: 2 days before the posting date, never before today */
    public static function deadlineFor(Carbon $postDate): Carbon
    {
        return $postDate->copy()->subDays(2)->max(today());
    }

    /**
     * On Customer approval: give every post without a task to the member of the right role
     * (Reel => Editor, others => Designer) with the fewest pending tasks. The SMM can change it later.
     */
    public static function autoAssign(Calendar $calendar, int $assignedBy, bool $approvedOnly = false): array
    {
        $creators = User::creators();
        $load = static::where('status', 'pending')->selectRaw('assigned_to, COUNT(*) as n')
            ->groupBy('assigned_to')->pluck('n', 'assigned_to')->all();

        // Brand team (Admin > Users > Brands): members ticked for this brand, plus members with no brands (they do all brands)
        $links = DB::table('client_user')->get(['client_id', 'user_id']);
        $hasBrands = $links->pluck('user_id')->unique();
        $brandTeam = $links->where('client_id', $calendar->client_id)->pluck('user_id');

        $created = [];
        // Reels kept for later (client's video not ready) get their task when the Customer approves them
        // $approvedOnly: the Customer is still checking the other rows
        $rows = $calendar->items()->doesntHave('task')->when($approvedOnly, fn ($q) => $q->where('client_status', 'approved'),
            fn ($q) => $q->where(fn ($w) => $w->whereNull('client_status')->orWhere('client_status', '!=', 'later')));
        foreach ($rows->get() as $item) {
            $roleMembers = $creators->filter(fn ($u) => in_array($u->role, $item->assigneeRoles(), true));
            $pool = $roleMembers->filter(fn ($u) => $brandTeam->contains($u->id) || ! $hasBrands->contains($u->id));
            $member = ($pool->isNotEmpty() ? $pool : $roleMembers) // nobody fits: any member of the role rather than no one
                ->sortBy(fn ($u) => [$load[$u->id] ?? 0, $u->name])->first();
            if (! $member) {
                continue; // no active member with that role: the SMM assigns it manually
            }

            $load[$member->id] = ($load[$member->id] ?? 0) + 1;
            $created[] = $item->task()->create([
                'assigned_to' => $member->id,
                'assigned_by' => $assignedBy,
                'deadline' => static::deadlineFor($item->post_date),
            ]);
        }

        return $created;
    }

    /**
     * Daily 9 am digest: ONE message per member listing their pending tasks that are
     * overdue, due today or due tomorrow. At most once a day (reminded_on). Returns how many members got one.
     */
    public static function sendDeadlineReminders(): int
    {
        $tasks = static::with(['assignee', 'item.calendar.client'])
            ->dueSoon()
            ->where(fn ($q) => $q->whereNull('reminded_on')->orWhereDate('reminded_on', '<', today()))
            ->get();

        $byMember = $tasks->groupBy('assigned_to');
        foreach ($byMember as $memberTasks) {
            $lines = $memberTasks->map(fn (Task $task) => '• '.$task->item->calendar->client->name
                .' · post '.$task->item->post_date->format('d M').' · '.lcfirst($task->dueLabel()));
            Notify::send([$memberTasks->first()->assignee], 'Your tasks for '.today()->format('d M'),
                $memberTasks->count().' task(s) need you:'."\n".$lines->implode("\n"), route('tasks.index'));
            static::whereKey($memberTasks->pluck('id'))->update(['reminded_on' => today()]);
        }

        return $byMember->count();
    }

    /** Pending tasks overdue, due today or due tomorrow (9 am digest + dashboard "Today's work") */
    public function scopeDueSoon($query)
    {
        return $query->where('status', 'pending')->whereNull('waiting_since')->whereDate('deadline', '<=', today()->addDay())->orderBy('deadline');
    }

    /** Pending past the deadline; one waiting for the Customer's new video (Reshoot) is not late */
    public function scopeLate($query)
    {
        return $query->where('status', 'pending')->whereNull('waiting_since')->whereDate('deadline', '<', today());
    }

    /** The Reel's editor (or Admin), once the Customer's video is there and before the Reel is uploaded; one request at a time */
    public function canAskReshoot(User $user): bool
    {
        return ($this->assigned_to === $user->id || $user->isAdmin())
            && $this->status === 'pending' && ! $this->waiting_since && $this->item->isReel()
            && $this->contents()->doesntExist()
            && $this->item->assets()->where('mime', 'like', 'video/%')->exists();
    }

    /** "Overdue since 03 Nov" / "Due today" / "Due tomorrow" */
    public function dueLabel(): string
    {
        return match (true) {
            $this->deadline->isTomorrow() => 'Due tomorrow',
            $this->deadline->isToday() => 'Due today',
            $this->deadline->isPast() => 'Overdue since '.$this->deadline->format('d M'),
            default => 'Due '.$this->deadline->format('d M'),
        };
    }

    /** One message per member, however many tasks one approval made */
    public static function notifyAssignees(array $tasks): void
    {
        foreach (collect($tasks)->groupBy('assigned_to') as $mine) {
            if ($mine->count() === 1) {
                $mine->first()->notifyAssignee();

                continue;
            }
            $lines = $mine->map(fn (Task $task) => '• '.$task->item->typeLabel().' · post date '.$task->item->post_date->format('d M').' · deadline '.$task->deadline->format('d M'));
            Notify::send([$mine->first()->assignee], $mine->count().' new tasks assigned',
                $mine->first()->item->calendar->client->name.":\n".$lines->implode("\n"), route('tasks.index'));
        }
    }

    public function notifyAssignee(): void
    {
        Notify::send([$this->assignee], 'New task assigned',
            $this->item->calendar->client->name.' · post date '.$this->item->post_date->format('d M').' · deadline '.$this->deadline->format('d M'),
            route('tasks.show', $this));
    }

    public function isOverdue(): bool
    {
        return $this->status === 'pending' && ! $this->waiting_since && $this->deadline->lt(today());
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(CalendarItem::class, 'calendar_item_id');
    }

    public function contents(): HasMany
    {
        return $this->hasMany(Content::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }
}
