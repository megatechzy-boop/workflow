<?php

namespace App\Support;

use App\Enums\Role;
use App\Models\DailyTask;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** Daily tasks per person and day: done / pending / missed, the month's %, and the Admin's morning summary */
class DailyTasks
{
    /** People who can get daily tasks: active Social Media Managers */
    public static function members(): Collection
    {
        return User::where('role', Role::SocialMediaManager)->where('is_active', true)->with('brands')->orderBy('name')->get();
    }

    /**
     * One person's tasks on a day, each with its tick of that day (or null).
     *
     * @return Collection<int, array{task: DailyTask, check: ?\App\Models\DailyTaskCheck}>
     */
    public static function day(User $user, Carbon $day): Collection
    {
        return DailyTask::dueOn($day)->where('user_id', $user->id)->with(['client', 'checks' => fn ($q) => $q->whereDate('date', $day)])
            ->orderByRaw('client_id is null')->orderBy('client_id')->orderBy('id')->get()
            ->map(fn (DailyTask $t) => ['task' => $t, 'check' => $t->checks->first()]);
    }

    /** Last working day before $day (Saturday on a Monday) */
    public static function previousWorkingDay(?Carbon $day = null): Carbon
    {
        $d = ($day ?? today())->copy()->subDay();
        while (! DailyTask::isWorkingDay($d)) {
            $d->subDay();
        }

        return $d;
    }

    /** Done ÷ due over the month's working days up to yesterday (today is not over yet), or null when nothing was due */
    public static function monthPercent(User $user, Carbon $month): ?int
    {
        $due = $done = 0;
        $end = min($month->copy()->endOfMonth(), today()->subDay());
        for ($d = $month->copy()->startOfMonth(); $d->lte($end); $d->addDay()) {
            $day = self::day($user, $d);
            $due += $day->count();
            $done += $day->whereNotNull('check')->count();
        }

        return $due ? (int) round($done / $due * 100) : null;
    }

    /** 09:30: the Admin hears what was missed on the last working day (nothing missed = no message) */
    public static function sendMissedSummary(): int
    {
        $day = self::previousWorkingDay();
        $lines = self::members()->map(function (User $u) use ($day) {
            $missed = self::day($u, $day)->whereNull('check');

            return $missed->isEmpty() ? null : $u->name.' missed '.$missed->count().': '.$missed->map(fn ($r) => $r['task']->label())->implode('; ');
        })->filter();
        if ($lines->isNotEmpty()) {
            Notify::send(Notify::role(Role::Admin), 'Daily tasks missed on '.$day->format('D, d M'), $lines->implode("\n"),
                route('admin.daily-tasks.index', ['date' => $day->toDateString()]));
        }

        return $lines->count();
    }
}
