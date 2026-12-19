<?php

namespace App\Http\Controllers;

use App\Models\Reshoot;
use App\Models\Task;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Task page: the Video Editor asks the Customer to shoot the video again, or takes it back */
class ReshootController extends Controller
{
    public function store(Request $request, Task $task): RedirectResponse
    {
        abort_unless($task->canAskReshoot($request->user()), 403);
        $data = $request->validate([
            'reason' => ['required', Rule::in(array_keys(Reshoot::REASONS))],
            'note' => ['required', 'string', 'min:5', 'max:300'],
        ], ['reason.required' => 'Pick a reason.', 'note.required' => 'Write what the client should do differently.']);

        Reshoot::ask($task, $request->user(), $data['reason'], trim($data['note']));

        return back()->with('status', 'Reshoot request sent to the client.');
    }

    public function destroy(Request $request, Task $task): RedirectResponse
    {
        abort_unless($task->assigned_to === $request->user()->id || $request->user()->isAdmin(), 403);
        Reshoot::cancel($task);

        return back()->with('status', 'Reshoot request cancelled.');
    }
}
