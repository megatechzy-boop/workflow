<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Problem;
use App\Models\User;
use App\Support\ProblemLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

/** Settings > Problem log (Admin) + the upload failures that browsers report */
class ProblemController extends Controller
{
    public function index(Request $request): View
    {
        $filter = $request->validate(['kind' => 'nullable|in:'.implode(',', array_keys(Problem::KINDS)), 'user' => 'nullable|integer',
            'from' => 'nullable|date', 'to' => 'nullable|date', 'show' => 'nullable|in:open,solved']);
        $query = Problem::when(($filter['show'] ?? 'open') === 'open', fn ($q) => $q->open(), fn ($q) => $q->whereNotNull('solved_at'))
            ->when($filter['user'] ?? null, fn ($q, $id) => $q->where('user_id', $id))
            ->when($filter['from'] ?? null, fn ($q, $day) => $q->where('last_at', '>=', Carbon::parse($day)->startOfDay()))
            ->when($filter['to'] ?? null, fn ($q, $day) => $q->where('last_at', '<=', Carbon::parse($day)->endOfDay()));

        return view('admin.problems', [
            'counts' => (clone $query)->selectRaw('kind, COUNT(*) as n')->groupBy('kind')->pluck('n', 'kind'),
            'problems' => $query->when($filter['kind'] ?? null, fn ($q, $kind) => $q->where('kind', $kind))
                ->with('user:id,name')->latest('last_at')->latest('id')->paginate(30)->withQueryString(),
            'users' => User::whereIn('id', Problem::whereNotNull('user_id')->select('user_id'))->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function solve(Problem $problem): RedirectResponse
    {
        $problem->update(['solved_at' => $problem->solved_at ? null : now()]);

        return back()->with('status', $problem->solved_at ? 'Marked as solved. It comes back by itself if it happens again.' : 'Opened again.');
    }

    /** The browser tells about an upload that did not reach the app (resources/js/upload-progress.js) */
    public function upload(Request $request): Response
    {
        $data = $request->validate(['path' => 'required|string|max:300', 'file' => 'nullable|string|max:300', 'percent' => 'required|integer|between:0,100',
            'reason' => 'required|in:network,offline,file,server,stalled,noanswer', 'status' => 'nullable|integer|between:400,599',
            'at' => 'required|integer|between:1700000000000,9999999999999']); // milliseconds
        $title = ['network' => 'Upload stopped: the connection broke', 'offline' => 'Upload stopped: no internet',
            'file' => 'Upload stopped: the file changed after it was picked', 'server' => 'Upload refused by the server',
            'stalled' => 'Upload stopped: no progress (connection stuck)', 'noanswer' => 'No answer after the upload (check if it was saved)'][$data['reason']]
            .(isset($data['status']) ? " ({$data['status']})" : '');
        $at = Carbon::createFromTimestampMs($data['at'])->setTimezone(config('app.timezone'));

        ProblemLog::record('upload', $title, trim(mb_substr($data['file'] ?? '', 0, 120)." stopped at {$data['percent']}%, ".$at->format('d M, g:i a')),
            'POST /'.ProblemLog::path((string) parse_url($data['path'], PHP_URL_PATH)), $request->user()->id);

        return response()->noContent();
    }
}
