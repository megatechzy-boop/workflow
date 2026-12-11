<?php

namespace App\Http\Controllers;

use App\Models\DailyTask;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** The person's own daily task: tick done today (+ optional note), or undo today's tick */
class DailyTaskCheckController extends Controller
{
    public function store(Request $request, DailyTask $dailyTask): RedirectResponse
    {
        $this->allow($request, $dailyTask);
        $note = $request->validate(['note' => ['nullable', 'string', 'max:300']])['note'] ?? null;
        $dailyTask->checks()->firstOrCreate(['date' => today()->toDateString()], ['done_at' => now(), 'note' => $note]);

        return back();
    }

    public function destroy(Request $request, DailyTask $dailyTask): RedirectResponse
    {
        $this->allow($request, $dailyTask);
        $dailyTask->checks()->whereDate('date', today())->delete();

        return back();
    }

    /** Only the person's own task, only one due today (past days stay as they were) */
    private function allow(Request $request, DailyTask $task): void
    {
        abort_unless($task->user_id === $request->user()->id && DailyTask::dueOn(today())->whereKey($task->id)->exists(), 403);
    }
}
