<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A task the Admin gives a team member (mostly an SMM) for every working day (Sunday off, like Attendance).
 * Each day is ticked once (DailyTaskCheck); a past working day without a tick is "Missed". Deleted = soft, so old days stay.
 */
class DailyTask extends Model
{
    use SoftDeletes;

    protected $fillable = ['user_id', 'client_id', 'title', 'details', 'starts_on', 'created_by'];

    /** The app's ready list: [title, one per brand?] */
    public const READY = [
        ['Reply to comments (Facebook + Instagram)', true],
        ['Reply to DMs / messages', true],
        ["Check today's post went live", true],
        ['Post 2-3 stories', true],
        ['Check Meta leads and add remarks', true],
        ['Check Google reviews, approve the 3-star replies', true],
        ['Engage with 10-15 local / niche accounts (like, comment)', true],
        ['Check approvals: what the Customer approved or sent back', false],
        ['Check designer / editor uploads and review them', false],
        ["Get tomorrow's captions + hashtags ready", false],
        ['Note trending reels / audio for the next calendar', false],
        ["Check competitors' pages, note good ideas", false],
    ];

    protected function casts(): array
    {
        return ['starts_on' => 'date'];
    }

    public static function isWorkingDay(Carbon $day): bool
    {
        return ! $day->isSunday();
    }

    /** Tasks due on a day: started by then, not deleted before it, and the day is a working day */
    public function scopeDueOn(Builder $query, Carbon $day): Builder
    {
        if (! self::isWorkingDay($day)) {
            return $query->whereRaw('1 = 0');
        }

        return $query->withTrashed()->whereDate('starts_on', '<=', $day)
            ->where(fn ($q) => $q->whereNull('deleted_at')->orWhereDate('deleted_at', '>', $day));
    }

    public function label(): string
    {
        return ($this->client ? $this->client->name.': ' : '').$this->title;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function checks(): HasMany
    {
        return $this->hasMany(DailyTaskCheck::class);
    }
}
