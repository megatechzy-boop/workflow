<?php

namespace App\Http\Controllers;

use App\Models\Attendance;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadFollowUp;
use App\Models\Payment;
use App\Support\LeadIntake;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

/**
 * Sales > Dashboard: the last 30 days of the CRM at a glance. A Sales Executive sees only their own leads
 * (Lead::visibleTo); the Admin sees everyone's, can pick one person, and also sees the money received (Billing).
 */
class CrmDashboardController extends Controller
{
    public const DAYS = 30;

    public function __invoke(Request $request): View|RedirectResponse
    {
        $user = $request->user();
        // A Sales Executive has it as Home (with check in / out)
        if ($user->isSalesExecutive() && ! $request->routeIs('dashboard')) {
            return redirect()->route('dashboard', $request->query());
        }
        $people = $user->isAdmin() ? LeadIntake::people() : collect();
        $person = $user->isAdmin() && $people->contains('id', (int) $request->person) ? (int) $request->person : null;

        $leads = fn (): Builder => Lead::primary()->visibleTo($user)->when($person, fn ($q) => $q->where('assigned_to', $person));
        $followUps = fn (): Builder => LeadFollowUp::whereHas('lead', fn ($q) => $q->primary()->visibleTo($user)
            ->when($person, fn ($w) => $w->where('assigned_to', $person)));

        $today = Carbon::today();
        $from = $today->copy()->subDays(self::DAYS - 1);
        $prevFrom = $from->copy()->subDays(self::DAYS);

        // Cards: this 30 days against the 30 before
        $newNow = $leads()->where('created_at', '>=', $from)->count();
        $newBefore = $leads()->whereBetween('created_at', [$prevFrom, $from])->count();
        $wonNow = $leads()->where('status', 'won')->where('won_at', '>=', $from)->count();
        $wonBefore = $leads()->where('status', 'won')->whereBetween('won_at', [$prevFrom, $from])->count();
        $open = $followUps()->whereNull('done_at');
        $dueToday = (clone $open)->whereBetween('due_at', [$today, $today->copy()->endOfDay()])->count();
        $missed = (clone $open)->where('due_at', '<', $today)->count();
        $doneToday = $followUps()->whereBetween('due_at', [$today, $today->copy()->endOfDay()])->whereNotNull('done_at')->count();

        // Money received (Admin only, all clients): receipts of the period
        $money = $user->isAdmin() ? [
            'now' => (float) Payment::where('date', '>=', $from->toDateString())->sum('amount'),
            'before' => (float) Payment::whereBetween('date', [$prevFrom->toDateString(), $from->copy()->subDay()->toDateString()])->sum('amount'),
        ] : null;

        // Chart: new and won leads per day
        $days = [];
        for ($i = 0; $i < self::DAYS; $i++) {
            $days[$from->copy()->addDays($i)->toDateString()] = ['new' => 0, 'won' => 0];
        }
        foreach ($leads()->where('created_at', '>=', $from)->pluck('created_at') as $at) {
            $days[$at->toDateString()]['new']++;
        }
        foreach ($leads()->where('status', 'won')->where('won_at', '>=', $from)->pluck('won_at') as $at) {
            if (isset($days[$at->toDateString()])) {
                $days[$at->toDateString()]['won']++;
            }
        }

        // Open leads table, one stage tab at a time
        $stage = in_array($request->stage, Lead::OPEN, true) ? $request->stage : 'all';
        $stageCounts = $leads()->whereIn('status', Lead::OPEN)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');
        $openLeads = $leads()->with('assignee')->whereIn('status', $stage === 'all' ? Lead::OPEN : [$stage])
            ->orderByRaw('next_follow_up_at is null')->orderBy('next_follow_up_at')->latest('id')->limit(8)->get();

        $untouched = (int) ($stageCounts['new'] ?? 0); // the first note makes New => Contacted

        return view('crm.dashboard', [
            'user' => $user, 'people' => $people, 'person' => $person,
            // Check in / out: only a Sales Executive's Home (the Admin's is on the Overview tab)
            'attendance' => $user->isSalesExecutive() ? Attendance::summary($user) : null,
            'route' => $request->routeIs('dashboard') ? 'dashboard' : 'crm.dashboard',
            'homeTab' => $user->isAdmin() && $request->routeIs('dashboard'), // Admin's Home > Sales tab
            'cards' => [
                'new' => [$newNow, $newBefore],
                'won' => [$wonNow, $wonBefore, $newNow ? (int) round($wonNow * 100 / $newNow) : 0],
                'followUps' => [$dueToday, $missed],
            ],
            'money' => $money,
            'days' => $days,
            'tip' => $this->tip($missed, $dueToday, $untouched, $stageCounts),
            'stage' => $stage, 'stageCounts' => $stageCounts, 'openLeads' => $openLeads,
            'tasks' => [
                ['Follow-ups today', "{$doneToday}/".($doneToday + $dueToday).' done', route('crm.follow-ups.index'), $dueToday === 0],
                ['Missed follow-ups', $missed.' missed', route('crm.follow-ups.index'), $missed === 0],
                ['New leads not called yet', $untouched.' left', route('crm.leads.index', ['stage' => 'new']), $untouched === 0],
                ['Proposal + Negotiation', ($stageCounts['proposal'] ?? 0) + ($stageCounts['negotiation'] ?? 0).' to close', route('crm.leads.index', ['stage' => 'proposal']), false],
            ],
            'activity' => LeadActivity::with(['lead', 'user'])
                ->whereIn('lead_id', $leads()->select('id'))
                ->latest('created_at')->latest('id')->limit(7)->get(),
            'upcoming' => $followUps()->with('lead')->whereNull('done_at')
                ->whereBetween('due_at', [$today->copy()->addDay(), $today->copy()->addDays(7)->endOfDay()])
                ->orderBy('due_at')->limit(5)->get(),
            'sources' => collect(Lead::CHANNELS)->map(fn ($label, $key) => [
                'label' => $label,
                'leads' => $leads()->where('channel', $key)->where('created_at', '>=', $from)->count(),
                'won' => $leads()->where('channel', $key)->where('status', 'won')->where('won_at', '>=', $from)->count(),
            ])->filter(fn ($s) => $s['leads'] || $s['won'])->sortByDesc('leads'),
        ]);
    }

    /** One line of advice from the numbers (no AI) */
    private function tip(int $missed, int $dueToday, int $untouched, $stageCounts): string
    {
        $closing = ($stageCounts['proposal'] ?? 0) + ($stageCounts['negotiation'] ?? 0);

        return match (true) {
            $missed > 0 => "{$missed} follow-up".($missed > 1 ? 's are' : ' is').' missed. Call those first, then today\'s.',
            $untouched > 0 => "{$untouched} new lead".($untouched > 1 ? 's have' : ' has').' no call yet. A quick first call wins more deals.',
            $dueToday > 0 => "{$dueToday} follow-up".($dueToday > 1 ? 's' : '').' due today. Finish them before evening.',
            $closing > 0 => "{$closing} lead".($closing > 1 ? 's are' : ' is').' in Proposal / Negotiation. A follow-up call can close them.',
            default => 'All caught up. Add new leads or check old Lost ones again.',
        };
    }
}
