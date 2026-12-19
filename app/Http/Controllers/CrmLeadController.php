<?php

namespace App\Http\Controllers;

use App\Models\AuditOrder;
use App\Models\Lead;
use App\Models\LeadFollowUp;
use App\Models\User;
use App\Support\LeadIntake;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * CRM step 4: My Leads (Admin: all leads), the lead page (stage, notes, follow-ups, call / WhatsApp) and Follow-ups.
 * A Sales Executive sees only the leads assigned to them (Lead::visibleTo); Admin assigns and makes Won leads clients.
 */
class CrmLeadController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        $base = Lead::primary()->visibleTo($user)
            ->when($request->q, fn ($q, $s) => $q->where(fn ($w) => $w->where('name', 'like', "%{$s}%")->orWhere('business', 'like', "%{$s}%")
                ->orWhere('phone', 'like', "%{$s}%")->orWhere('email', 'like', "%{$s}%")->orWhere('city', 'like', "%{$s}%")))
            ->when($user->isAdmin() && $request->assignee, fn ($q) => $request->assignee === 'none'
                ? $q->whereNull('assigned_to') : $q->where('assigned_to', (int) $request->assignee))
            ->when(isset(AuditOrder::FILTERS[(string) $request->query('audit')]), fn ($q) => $q->whereHas('audits', fn ($a) => $a->state($request->query('audit'))))
            ->when($request->due, fn ($q) => $q->whereIn('status', Lead::OPEN)->where('next_follow_up_at', '<=', now()->endOfDay()));

        $counts = (clone $base)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');
        $stage = $request->input('stage', 'open');
        $leads = (clone $base)->with('assignee', 'audits')
            ->when($stage === 'open', fn ($q) => $q->whereIn('status', Lead::OPEN))
            ->when(isset(Lead::STATUSES[$stage]), fn ($q) => $q->where('status', $stage))
            ->orderByRaw('next_follow_up_at is null')->orderBy('next_follow_up_at')->latest('id')
            ->paginate(30)->withQueryString();

        return view('crm.leads.index', [
            'leads' => $leads, 'counts' => $counts, 'stage' => $stage,
            'openCount' => $counts->only(Lead::OPEN)->sum(),
            'dueCount' => Lead::primary()->visibleTo($user)->whereIn('status', Lead::OPEN)->where('next_follow_up_at', '<=', now()->endOfDay())->count(),
            'people' => $user->isAdmin() ? LeadIntake::people() : collect(),
            // ₹499 audits: forms and payments per ad (refunded ones are left out)
            'auditAds' => AuditOrder::whereHas('lead', fn ($q) => $q->visibleTo($user))->whereNull('refunded_at')
                ->selectRaw('ad, count(*) as forms, count(paid_at) as paid')->groupBy('ad')->orderByDesc('paid')->orderByDesc('forms')->get(),
        ]);
    }

    public function create(Request $request): View
    {
        return view('crm.leads.form', ['lead' => null, 'people' => $request->user()->isAdmin() ? LeadIntake::people() : collect()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validate($this->rules() + [
            'assigned_to' => [Rule::excludeIf(! $user->isAdmin()), 'nullable', Rule::in(LeadIntake::people()->pluck('id'))],
        ], self::MESSAGES);

        // One lead per number: added by hand, a repeat is refused (website / Meta enquiries are kept as duplicates instead)
        if ($existing = LeadIntake::existing($data['phone'])) {
            $mine = Lead::visibleTo($user)->whereKey($existing->id)->exists();

            return back()->withInput()->withErrors(['phone' => $mine
                ? "This number is already a lead: {$existing->name}."
                : 'This number is already a lead'.($existing->assignee ? ' of '.$existing->assignee->name : '').'. Ask the Admin.'])
                ->with('existingLead', $mine ? $existing->id : null);
        }

        $assignTo = isset($data['assigned_to']) ? User::find($data['assigned_to']) : null;
        unset($data['assigned_to']);
        $lead = LeadIntake::capture($data, 'manual', $user, $assignTo);

        return redirect()->route('crm.leads.show', $lead)->with('status', 'Lead added.');
    }

    public function edit(Request $request, Lead $lead): View
    {
        $this->authorizeLead($request, $lead);

        return view('crm.leads.form', ['lead' => $lead, 'people' => collect()]);
    }

    /** Fix the details (name, number…); a number that is already another lead is refused */
    public function update(Request $request, Lead $lead): RedirectResponse
    {
        $this->authorizeLead($request, $lead);
        $data = $request->validate($this->rules($lead), self::MESSAGES) + ['needs' => null];

        $existing = LeadIntake::existing($data['phone']);
        if ($existing && $existing->id !== $lead->id) {
            return back()->withInput()->withErrors(['phone' => 'This number is already another lead'
                .($existing->assignee ? ' of '.$existing->assignee->name : '').'.']);
        }

        $lead->fill($data);
        $changed = array_keys($lead->getDirty());
        $lead->save();
        if ($changed) {
            $labels = ['alt_phone' => 'other phone', 'source_detail' => 'where from', 'expected_value' => 'expected value', 'business' => 'business'];
            $lead->log('edited', 'Details changed: '.collect($changed)->map(fn ($f) => $labels[$f] ?? $f)->implode(', '), $request->user(), ['fields' => $changed]);
        }

        return redirect()->route('crm.leads.show', $lead)->with('status', $changed ? 'Lead saved.' : 'Nothing changed.');
    }

    public function show(Request $request, Lead $lead): View|RedirectResponse
    {
        if ($lead->duplicate_of_id) {
            return redirect()->route('crm.leads.show', $lead->duplicate_of_id);
        }
        $this->authorizeLead($request, $lead);
        $lead->load(['assignee', 'client', 'activities.user', 'followUps.assignee', 'audits', 'duplicates' => fn ($q) => $q->latest('id')]);

        return view('crm.leads.show', [
            'lead' => $lead,
            'people' => $request->user()->isAdmin() ? LeadIntake::people() : collect(),
        ]);
    }

    public function stage(Request $request, Lead $lead): RedirectResponse
    {
        $this->authorizeLead($request, $lead);
        $data = $request->validate([
            'status' => ['required', Rule::in(array_keys(Lead::STATUSES))],
            'lost_reason' => ['nullable', 'required_if:status,lost', 'string', 'max:500'],
            'expected_value' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
        ], ['lost_reason.required_if' => 'Write why the lead was lost.']);

        $from = $lead->status;
        $lead->fill([
            'status' => $data['status'],
            'lost_reason' => $data['status'] === 'lost' ? $data['lost_reason'] : null,
            'won_at' => $data['status'] === 'won' ? ($lead->won_at ?? now()) : null,
            'lost_at' => $data['status'] === 'lost' ? ($lead->lost_at ?? now()) : null,
        ]);
        if ($request->filled('expected_value')) {
            $lead->expected_value = $data['expected_value'];
        }
        $lead->save();

        if ($from !== $lead->status) {
            $lead->log('status_changed', Lead::STATUSES[$from].' → '.Lead::STATUSES[$lead->status]
                .($lead->status === 'lost' ? ': '.$lead->lost_reason : ''), $request->user(), ['from' => $from, 'to' => $lead->status]);
        }
        // Closed: its open follow-ups are not needed any more
        if (! $lead->isOpen()) {
            $lead->followUps()->whereNull('done_at')->update(['done_at' => now(), 'outcome' => 'Closed: '.Lead::STATUSES[$lead->status]]);
            $lead->refreshNextFollowUp();
        }

        return back()->with('status', 'Stage saved.');
    }

    public function note(Request $request, Lead $lead): RedirectResponse
    {
        $this->authorizeLead($request, $lead);
        $data = $request->validate(['body' => ['required', 'string', 'max:2000']]);

        $lead->log('note', $data['body'], $request->user());
        if ($lead->status === 'new') { // first word with the lead
            $lead->update(['status' => 'contacted']);
            $lead->log('status_changed', 'New → Contacted', $request->user(), ['from' => 'new', 'to' => 'contacted']);
        }

        return back()->with('status', 'Note saved.');
    }

    public function assign(Request $request, Lead $lead): RedirectResponse
    {
        abort_unless($request->user()->isAdmin(), 403);
        $data = $request->validate(['assigned_to' => ['required', Rule::in(LeadIntake::people()->pluck('id'))]]);

        $to = User::find($data['assigned_to']);
        LeadIntake::assign($lead, $to, $request->user());
        $lead->followUps()->whereNull('done_at')->update(['assigned_to' => $to->id]);

        return back()->with('status', 'Lead given to '.$to->name.'.');
    }

    public function storeFollowUp(Request $request, Lead $lead): RedirectResponse
    {
        $this->authorizeLead($request, $lead);
        $data = $request->validate([
            'due_at' => ['required', 'date'],
            'type' => ['required', Rule::in(array_keys(LeadFollowUp::TYPES))],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $followUp = $lead->followUps()->create($data + ['assigned_to' => $lead->assigned_to ?? $request->user()->id, 'created_by' => $request->user()->id]);
        $lead->refreshNextFollowUp();
        $lead->log('follow_up', LeadFollowUp::TYPES[$followUp->type].' on '.$followUp->due_at->format('d M, h:i a')
            .($followUp->note ? ': '.$followUp->note : ''), $request->user(), ['follow_up_id' => $followUp->id]);

        return back()->with('status', 'Follow-up added.');
    }

    /** "Send reminder": the follow-up reminder template on WhatsApp */
    public function remindFollowUp(Request $request, LeadFollowUp $followUp): RedirectResponse
    {
        $this->authorizeLead($request, $followUp->lead);
        try {
            \App\Support\WhatsAppSend::reminder($followUp, $request->user());
        } catch (\Throwable $e) {
            return back()->withErrors(['whatsapp' => $e->getMessage()]);
        }

        return back()->with('status', 'WhatsApp reminder sent to '.$followUp->lead->name.'.');
    }

    public function doneFollowUp(Request $request, LeadFollowUp $followUp): RedirectResponse
    {
        $lead = $followUp->lead;
        $this->authorizeLead($request, $lead);
        $data = $request->validate(['outcome' => ['nullable', 'string', 'max:500']]);

        if (! $followUp->done_at) {
            $followUp->update(['done_at' => now(), 'outcome' => $data['outcome'] ?? null]);
            $lead->refreshNextFollowUp();
            $lead->log('follow_up_done', LeadFollowUp::TYPES[$followUp->type].' done'.(filled($data['outcome'] ?? null) ? ': '.$data['outcome'] : ''),
                $request->user(), ['follow_up_id' => $followUp->id]);
        }

        return back()->with('status', 'Follow-up done.');
    }

    /** Open follow-ups: Missed, Today, Upcoming */
    public function followUps(Request $request): View
    {
        $user = $request->user();
        $rows = LeadFollowUp::whereNull('done_at')->with(['lead', 'assignee'])
            ->whereHas('lead', fn ($q) => $q->primary()->visibleTo($user))
            ->orderBy('due_at')->limit(300)->get();
        $today = Carbon::today();

        return view('crm.follow-ups', ['groups' => [
            'Missed' => $rows->filter(fn ($f) => $f->due_at->lt($today)),
            'Today' => $rows->filter(fn ($f) => $f->due_at->isSameDay($today)),
            'Upcoming' => $rows->filter(fn ($f) => $f->due_at->gt($today->copy()->endOfDay())),
        ]]);
    }

    private const MESSAGES = ['phone.regex' => 'Enter a valid phone / WhatsApp number.', 'alt_phone.regex' => 'Enter a valid phone number.'];

    /** Lead details (add + edit); a website lead may keep its own "needs" (the website's service names) */
    private function rules(?Lead $lead = null): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'phone' => ['required', 'string', 'max:30', 'regex:/^[0-9 +()-]{7,}$/'],
            'alt_phone' => ['nullable', 'string', 'max:30', 'regex:/^[0-9 +()-]{7,}$/'],
            'business' => ['nullable', 'string', 'max:150'],
            'email' => ['nullable', 'email', 'max:150'],
            'city' => ['nullable', 'string', 'max:100'],
            'needs' => ['nullable', 'array'],
            'needs.*' => [Rule::in(array_merge(Lead::NEEDS, $lead?->needs ?? []))],
            'expected_value' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'source_detail' => ['nullable', 'string', 'max:150'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    private function authorizeLead(Request $request, Lead $lead): void
    {
        abort_unless(Lead::visibleTo($request->user())->whereKey($lead->id)->exists(), 403);
    }
}
