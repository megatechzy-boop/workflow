<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\DailyTask;
use App\Support\DailyTasks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Team > Daily tasks (Admin): give SMMs work for every working day, see who did what */
class DailyTaskController extends Controller
{
    public function index(Request $request): View
    {
        $day = Carbon::parse($request->query('date', today()->toDateString()))->startOfDay();
        $day = $day->gt(today()) ? today() : $day;
        $members = DailyTasks::members();

        return view('admin.daily-tasks', [
            'day' => $day, 'members' => $members, 'ready' => DailyTask::READY,
            'rows' => $members->mapWithKeys(fn ($u) => [$u->id => DailyTasks::day($u, $day)]),
            'percent' => $members->mapWithKeys(fn ($u) => [$u->id => DailyTasks::monthPercent($u, $day->copy())]),
            'edit' => $request->integer('edit') ? DailyTask::find($request->integer('edit')) : null,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        DailyTask::create($data + ['starts_on' => today(), 'created_by' => $request->user()->id]);

        return back()->with('status', 'Task added. It shows on their Home from today.');
    }

    /** The app's ready list: ticked tasks for one person, the "per brand" ones once for each ticked brand */
    public function storeReady(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'user_id' => ['required', Rule::in(DailyTasks::members()->pluck('id'))],
            'ready' => ['required', 'array'], 'ready.*' => ['integer', Rule::in(array_keys(DailyTask::READY))],
            'brands' => ['array'], 'brands.*' => ['integer', 'exists:clients,id'],
        ]);
        $made = 0;
        foreach ($data['ready'] as $i) {
            [$title, $perBrand] = DailyTask::READY[$i];
            foreach ($perBrand ? ($data['brands'] ?? []) : [null] as $brand) {
                $made += DailyTask::firstOrCreate(['user_id' => $data['user_id'], 'client_id' => $brand, 'title' => $title],
                    ['starts_on' => today(), 'created_by' => $request->user()->id])->wasRecentlyCreated ? 1 : 0;
            }
        }

        return back()->with('status', $made.' task(s) added.'.(collect($data['ready'])->contains(fn ($i) => DailyTask::READY[$i][1]) && empty($data['brands']) ? ' Per-brand tasks need a brand ticked.' : ''));
    }

    public function update(Request $request, DailyTask $dailyTask): RedirectResponse
    {
        $dailyTask->update($this->validated($request));

        return redirect()->route('admin.daily-tasks.index')->with('status', 'Task saved.');
    }

    public function destroy(DailyTask $dailyTask): RedirectResponse
    {
        $dailyTask->delete(); // soft: past days keep it

        return back()->with('status', 'Task deleted. Past days still show it.');
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'user_id' => ['required', Rule::in(DailyTasks::members()->pluck('id'))],
            'client_id' => ['nullable', 'exists:clients,id'],
            'title' => ['required', 'string', 'max:150'],
            'details' => ['nullable', 'string', 'max:500'],
        ]);
    }
}
