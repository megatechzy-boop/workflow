<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\Client;
use App\Models\Lead;
use App\Models\User;
use App\Support\LeadIntake;
use App\Support\Notify;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Public enquiry form (no login) => Leads list for people who manage clients */
class LeadController extends Controller
{
    public function form(): View
    {
        return view('leads.enquiry');
    }

    public function submit(Request $request): RedirectResponse
    {
        // Honeypot: real people never fill the hidden "website" field
        if (filled($request->input('website'))) {
            return redirect()->route('enquiry.thanks');
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'business' => ['nullable', 'string', 'max:150'],
            'phone' => ['required', 'string', 'max:30', 'regex:/^[0-9 +()-]{7,}$/'],
            'email' => ['nullable', 'email', 'max:150'],
            'needs' => ['required', 'array', 'min:1'],
            'needs.*' => [Rule::in(Lead::NEEDS)],
            'goal' => ['required', 'string', 'max:2000'],
            'budget' => ['nullable', Rule::in(Lead::BUDGETS)],
            'timeline' => ['nullable', Rule::in(Lead::TIMELINES)],
            'source' => ['nullable', 'string', 'max:150'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ], ['phone.regex' => 'Enter a valid phone / WhatsApp number.', 'needs.required' => 'Pick at least one option.']);

        // CRM: assigned (least-loaded Sales Executive, else Admin) and that person is told by LeadIntake; Admins get a bell only
        $lead = LeadIntake::capture($data, 'website');
        $this->tellAdmins($lead);

        return redirect()->route('enquiry.thanks');
    }

    /**
     * www.megatechzy.com's contact form sends each valid enquiry here (server to server, after its own spam checks),
     * signed with the shared WEBSITE_LEAD_TOKEN. Same intake as /enquiry: assigned + told, a repeat number is a duplicate.
     */
    public function website(Request $request): JsonResponse
    {
        $token = (string) config('services.website_lead.token');
        abort_if($token === '' || ! hash_equals($token, (string) $request->header('X-Lead-Token')), 403);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'phone' => ['required', 'string', 'max:30', 'regex:/^[0-9 +()-]{7,}$/'],
            'email' => ['nullable', 'email', 'max:150'],
            'company' => ['nullable', 'string', 'max:150'],
            'service' => ['nullable', 'string', 'max:150'],
            'message' => ['nullable', 'string', 'max:2000'],
            'context' => ['nullable', 'string', 'max:150'],
        ]);

        $lead = LeadIntake::capture([
            'name' => $data['name'], 'phone' => $data['phone'], 'email' => $data['email'] ?? null,
            'business' => $data['company'] ?? null, 'needs' => filled($data['service'] ?? null) ? [$data['service']] : null,
            'goal' => $data['message'] ?? null, 'source_detail' => $data['context'] ?? 'www.megatechzy.com',
        ], 'website');
        $this->tellAdmins($lead);

        return response()->json(['ok' => true, 'lead' => $lead->id, 'duplicate' => (bool) $lead->duplicate_of_id]);
    }

    /** A new (not repeat) website lead: Admins get a bell, the person it went to was told by LeadIntake */
    private function tellAdmins(Lead $lead): void
    {
        if (! $lead->duplicate_of_id) {
            Notify::send(
                User::where('role', Role::Admin)->where('is_active', true)->whereKeyNot($lead->assigned_to)->get(),
                'New enquiry', $lead->name.($lead->business ? " ({$lead->business})" : '').' · '.implode(', ', $lead->needs ?? []),
                route('crm.leads.show', $lead), mail: false
            );
        }
    }

    public function thanks(): View
    {
        return view('leads.thanks');
    }

    /** Old Leads page: the CRM list took its place */
    public function index(): RedirectResponse
    {
        return redirect()->route('crm.leads.index');
    }

    /** Won: make the client (brand) from the lead and open it to pick a package (Admin only) */
    public function convert(Request $request, Lead $lead): RedirectResponse
    {
        abort_unless($request->user()->isAdmin(), 403);
        $client = $lead->client ?? Client::create([
            'name' => $lead->business ?: $lead->name,
            'contact_email' => $lead->email,
            'phone' => $lead->phone,
            'notes' => trim("Contact: {$lead->name}\nNeeds: ".implode(', ', $lead->needs ?? [])."\nGoal: {$lead->goal}"),
        ]);
        $from = $lead->status;
        $lead->update(['status' => 'won', 'client_id' => $client->id, 'won_at' => $lead->won_at ?? now(), 'lost_at' => null]);
        $lead->log('converted', 'Made client: '.$client->name, $request->user(), $from === 'won' ? [] : ['from' => $from, 'to' => 'won']);

        return redirect()->route('clients.edit', $client)->with('status', 'Client created from the enquiry. Choose a package.');
    }
}
