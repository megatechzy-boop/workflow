<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Lead;
use App\Models\LeadFollowUp;
use App\Models\User;
use App\Support\LeadIntake;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** CRM steps 3 + 4: lead intake (assignment, duplicates) and the My Leads / lead / Follow-ups pages */
class CrmLeadsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $sam;

    private User $tara;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => Role::Admin]);
        $this->sam = User::factory()->create(['role' => Role::SalesExecutive, 'name' => 'Sam']);
        $this->tara = User::factory()->create(['role' => Role::SalesExecutive, 'name' => 'Tara']);
    }

    private function lead(User $to, string $phone, string $name = 'Lead', string $status = 'new'): Lead
    {
        return Lead::create(['name' => $name, 'phone' => $phone, 'channel' => 'manual', 'assigned_to' => $to->id, 'status' => $status]);
    }

    public function test_intake_gives_the_lead_to_the_least_loaded_active_sales_executive(): void
    {
        $this->lead($this->sam, '9000000001');
        $this->lead($this->sam, '9000000002', 'Closed', 'won'); // closed leads do not count
        User::factory()->create(['role' => Role::SalesExecutive, 'is_active' => false]);

        $lead = LeadIntake::capture(['name' => 'Ravi', 'phone' => '9000000003'], 'website');
        $this->assertSame($this->tara->id, $lead->assigned_to);
        $this->assertSame(['assigned', 'created'], $lead->activities()->pluck('type')->sort()->values()->all());
        $this->assertSame(1, $this->tara->notifications()->count());

        $this->lead($this->tara, '9000000004');
        $this->assertSame($this->sam->id, LeadIntake::pickAssignee()->id); // 1 open each: lower id first
    }

    public function test_no_active_sales_executive_goes_to_admin(): void
    {
        User::where('role', Role::SalesExecutive)->update(['is_active' => false]);

        $lead = LeadIntake::capture(['name' => 'Ravi', 'phone' => '9000000003'], 'website');
        $this->assertSame($this->admin->id, $lead->assigned_to);
    }

    public function test_same_number_again_reopens_a_lost_lead_and_tells_its_owner(): void
    {
        $first = $this->lead($this->sam, '9000000001', 'Old', 'lost');

        $again = LeadIntake::capture(['name' => 'Old again', 'phone' => '+91 90000 00001'], 'website');
        $this->assertSame($first->id, $again->duplicate_of_id);
        $this->assertNull($again->assigned_to);
        $this->assertSame('new', $first->fresh()->status);
        $this->assertSame(1, $this->sam->notifications()->count());
        $this->assertSame(2, Lead::count());
    }

    public function test_admin_sees_all_sales_executive_only_their_own(): void
    {
        $mine = $this->lead($this->sam, '9000000001', 'Sam lead');
        $other = $this->lead($this->tara, '9000000002', 'Tara lead');

        $this->actingAs($this->admin)->get(route('crm.leads.index'))->assertOk()->assertSee('Sam lead')->assertSee('Tara lead');
        $this->actingAs($this->sam)->get(route('crm.leads.index'))->assertOk()->assertSee('My Leads')->assertSee('Sam lead')->assertDontSee('Tara lead');
        $this->actingAs($this->sam)->get(route('crm.leads.show', $mine))->assertOk()->assertSee('wa.me/919000000001', false);
        $this->actingAs($this->sam)->get(route('crm.leads.show', $other))->assertForbidden();
        $this->actingAs($this->sam)->post(route('crm.leads.notes', $other), ['body' => 'x'])->assertForbidden();
        $this->actingAs($this->sam)->post(route('crm.leads.assign', $mine), ['assigned_to' => $this->sam->id])->assertForbidden();

        $smm = User::factory()->create(['role' => Role::SocialMediaManager]);
        $this->actingAs($smm)->get(route('crm.leads.index'))->assertForbidden();
        $manager = User::factory()->create(['role' => Role::Manager]);
        $this->actingAs($manager)->get(route('crm.leads.index'))->assertForbidden();
    }

    public function test_sales_executive_adds_a_lead_and_a_repeat_number_is_refused(): void
    {
        $this->actingAs($this->sam)->get(route('crm.leads.create'))->assertOk()->assertDontSee('Give to');
        $this->actingAs($this->sam)->post(route('crm.leads.store'), ['name' => 'Walk-in', 'phone' => '98765 43210', 'city' => 'Pune'])
            ->assertRedirect();
        $lead = Lead::sole();
        $this->assertSame(['manual', $this->sam->id, $this->sam->id], [$lead->channel, $lead->assigned_to, $lead->created_by]);
        $this->assertSame(0, $this->sam->notifications()->count()); // not told about their own lead

        $this->actingAs($this->tara)->post(route('crm.leads.store'), ['name' => 'Again', 'phone' => '+91 98765-43210'])
            ->assertSessionHasErrors('phone');
        $this->assertSame(1, Lead::count());
    }

    public function test_admin_adds_a_lead_for_someone(): void
    {
        $this->actingAs($this->admin)->get(route('crm.leads.create'))->assertOk()->assertSee('Give to');
        $this->actingAs($this->admin)->post(route('crm.leads.store'), ['name' => 'Ref', 'phone' => '9123456780', 'assigned_to' => $this->tara->id]);
        $this->assertSame($this->tara->id, Lead::sole()->assigned_to);

        $this->actingAs($this->admin)->post(route('crm.leads.store'), ['name' => 'Auto', 'phone' => '9123456781']);
        $this->assertSame($this->sam->id, Lead::where('name', 'Auto')->value('assigned_to')); // Sam had none
    }

    public function test_stage_notes_and_lost_needs_a_reason(): void
    {
        $lead = $this->lead($this->sam, '9000000001');
        $this->actingAs($this->sam);

        $this->post(route('crm.leads.notes', $lead), ['body' => 'Called, will call back'])->assertRedirect();
        $this->assertSame('contacted', $lead->fresh()->status); // first note: New => Contacted

        $this->post(route('crm.leads.stage', $lead), ['status' => 'lost'])->assertSessionHasErrors('lost_reason');
        $this->post(route('crm.leads.stage', $lead), ['status' => 'proposal', 'expected_value' => 15000]);
        $this->assertSame(['proposal', '15000.00'], [$lead->fresh()->status, $lead->fresh()->expected_value]);

        LeadFollowUp::create(['lead_id' => $lead->id, 'assigned_to' => $this->sam->id, 'due_at' => now()->addDay()]);
        $this->post(route('crm.leads.stage', $lead), ['status' => 'lost', 'lost_reason' => 'Price']);
        $lead->refresh();
        $this->assertSame(['lost', 'Price'], [$lead->status, $lead->lost_reason]);
        $this->assertNotNull($lead->lost_at);
        $this->assertNull($lead->next_follow_up_at); // open follow-ups closed with it
        $this->assertSame(3, $lead->activities()->where('type', 'status_changed')->count());

        $this->get(route('crm.leads.show', $lead))->assertSee('Called, will call back')->assertSee('Proposal → Lost: Price');
    }

    public function test_follow_ups_add_done_and_list(): void
    {
        $lead = $this->lead($this->sam, '9000000001', 'Asha');
        $other = $this->lead($this->tara, '9000000002', 'Tara lead');
        LeadFollowUp::create(['lead_id' => $other->id, 'assigned_to' => $this->tara->id, 'due_at' => now()]);
        $this->actingAs($this->sam);

        $this->post(route('crm.leads.follow-ups.store', $lead), ['type' => 'call', 'due_at' => now()->subDay()->format('Y-m-d H:i'), 'note' => 'Send price']);
        $this->post(route('crm.leads.follow-ups.store', $lead), ['type' => 'whatsapp', 'due_at' => now()->addDays(3)->format('Y-m-d H:i')]);
        $missed = $lead->followUps()->first();
        $this->assertSame($missed->due_at->format('Y-m-d H:i'), $lead->fresh()->next_follow_up_at->format('Y-m-d H:i'));

        $this->get(route('crm.follow-ups.index'))->assertOk()->assertSeeInOrder(['Missed (1)', 'Asha', 'Today (0)', 'Upcoming (1)'])->assertDontSee('Tara lead');
        $this->get(route('crm.leads.index', ['due' => 1]))->assertSee('Asha');

        $this->post(route('crm.follow-ups.done', $missed), ['outcome' => 'Price sent'])->assertRedirect();
        $this->assertNotNull($missed->fresh()->done_at);
        $this->assertTrue($lead->fresh()->next_follow_up_at->isFuture());
        $this->post(route('crm.follow-ups.done', $other->followUps()->sole()))->assertForbidden();
    }

    public function test_admin_reassigns_and_the_new_owner_is_told(): void
    {
        $lead = $this->lead($this->sam, '9000000001');
        LeadFollowUp::create(['lead_id' => $lead->id, 'assigned_to' => $this->sam->id, 'due_at' => now()->addDay()]);

        $this->actingAs($this->admin)->post(route('crm.leads.assign', $lead), ['assigned_to' => $this->tara->id])->assertRedirect();
        $this->assertSame($this->tara->id, $lead->fresh()->assigned_to);
        $this->assertSame($this->tara->id, $lead->followUps()->sole()->assigned_to);
        $this->assertSame(1, $this->tara->notifications()->count());
        $this->actingAs($this->sam)->get(route('crm.leads.show', $lead))->assertForbidden();
    }

    public function test_duplicate_opens_its_first_lead_and_won_lead_becomes_a_client(): void
    {
        $first = $this->lead($this->sam, '9000000001', 'Asha');
        $again = Lead::create(['name' => 'Asha web', 'phone' => '09000000001', 'channel' => 'website', 'goal' => 'More calls']);

        $this->actingAs($this->sam)->get(route('crm.leads.show', $again))->assertRedirect(route('crm.leads.show', $first));
        $this->actingAs($this->sam)->get(route('crm.leads.show', $first))->assertSee('Enquired again (1)')->assertSee('More calls');
        $this->actingAs($this->sam)->get(route('crm.leads.index'))->assertDontSee('Asha web');

        $first->update(['status' => 'won']);
        $this->actingAs($this->sam)->get(route('crm.leads.show', $first))->assertDontSee('Make client');
        $this->actingAs($this->admin)->get(route('crm.leads.show', $first))->assertSee('Make client');
        $this->actingAs($this->admin)->post(route('leads.convert', $first))->assertRedirect();
        $this->assertSame('Asha', $first->fresh()->client->name);
    }

    public function test_website_contact_form_sends_leads_with_the_shared_token(): void
    {
        $form = ['name' => 'Asha', 'phone' => '+91 98765 43210', 'email' => 'asha@example.com', 'company' => 'Asha Dental',
            'service' => 'Local SEO', 'message' => 'Need more patients', 'context' => 'Contact page'];

        $this->postJson(route('webhooks.website-lead'), $form)->assertForbidden(); // no token set on the server: closed
        config(['services.website_lead.token' => 'shared-secret-123']);
        $this->postJson(route('webhooks.website-lead'), $form, ['X-Lead-Token' => 'wrong'])->assertForbidden();
        $this->postJson(route('webhooks.website-lead'), ['name' => 'x'], ['X-Lead-Token' => 'shared-secret-123'])->assertUnprocessable();
        $this->assertSame(0, Lead::count());

        $this->postJson(route('webhooks.website-lead'), $form, ['X-Lead-Token' => 'shared-secret-123'])->assertOk()->assertJson(['ok' => true, 'duplicate' => false]);
        $lead = Lead::sole();
        $this->assertSame(['website', 'Asha Dental', ['Local SEO'], 'Need more patients', 'Contact page', $this->sam->id],
            [$lead->channel, $lead->business, $lead->needs, $lead->goal, $lead->source_detail, $lead->assigned_to]);
        $this->assertSame(1, $this->sam->notifications()->count());
        $this->assertSame(1, $this->admin->notifications()->count()); // bell

        $this->postJson(route('webhooks.website-lead'), $form, ['X-Lead-Token' => 'shared-secret-123'])->assertJson(['duplicate' => true]);
        $this->assertSame(2, Lead::count());
    }

    public function test_edit_lead_details(): void
    {
        $lead = Lead::create(['name' => 'Asha', 'phone' => '9000000001', 'channel' => 'website', 'assigned_to' => $this->sam->id, 'needs' => ['Local SEO']]);
        $this->lead($this->tara, '9000000002', 'Tara lead');

        $this->actingAs($this->tara)->get(route('crm.leads.edit', $lead))->assertForbidden();
        $this->actingAs($this->tara)->put(route('crm.leads.update', $lead), ['name' => 'X', 'phone' => '9000000001'])->assertForbidden();

        $this->actingAs($this->sam)->get(route('crm.leads.edit', $lead))->assertOk()->assertSee('Edit lead')->assertSee('Local SEO');
        $this->put(route('crm.leads.update', $lead), ['name' => 'Asha', 'phone' => '+91 90000 00002'])->assertSessionHasErrors('phone');
        $this->assertSame('9000000001', $lead->fresh()->phone);

        $this->put(route('crm.leads.update', $lead), ['name' => 'Asha Mehta', 'phone' => '9000000003', 'city' => 'Pune', 'needs' => ['Local SEO', 'SEO']])
            ->assertRedirect(route('crm.leads.show', $lead));
        $lead->refresh();
        $this->assertSame(['Asha Mehta', '9000000003', 'Pune', ['Local SEO', 'SEO']], [$lead->name, $lead->phone_key, $lead->city, $lead->needs]);
        $this->assertStringContainsString('name, phone', $lead->activities()->where('type', 'edited')->sole()->body);
        $this->assertNull(Lead::where('phone_key', '9000000001')->first()); // old number is free again
    }

    public function test_nine_am_follow_up_reminder(): void
    {
        $this->travelTo('2026-12-10 09:00');
        $asha = $this->lead($this->sam, '9000000001', 'Asha');
        $won = $this->lead($this->sam, '9000000002', 'Won', 'won');
        $tara = $this->lead($this->tara, '9000000003', 'Tara lead');
        LeadFollowUp::create(['lead_id' => $asha->id, 'assigned_to' => $this->sam->id, 'due_at' => '2026-12-10 11:00']);
        LeadFollowUp::create(['lead_id' => $asha->id, 'assigned_to' => $this->sam->id, 'due_at' => '2026-12-08 11:00']);
        LeadFollowUp::create(['lead_id' => $won->id, 'assigned_to' => $this->sam->id, 'due_at' => '2026-12-10 11:00']); // closed lead
        LeadFollowUp::create(['lead_id' => $tara->id, 'assigned_to' => $this->tara->id, 'due_at' => '2026-12-12 11:00']); // later
        LeadFollowUp::create(['lead_id' => $tara->id, 'assigned_to' => $this->tara->id, 'due_at' => '2026-12-09 11:00', 'done_at' => now()]);

        $this->artisan('crm:followups')->expectsOutput('1 person(s) reminded.')->assertSuccessful();
        $this->assertSame('1 today, 1 missed', $this->sam->notifications()->sole()->data['message']);
        $this->assertSame(0, $this->tara->notifications()->count());
        $this->assertSame('Team follow-ups missed', $this->admin->notifications()->sole()->data['title']);
    }

    public function test_enquiry_turnstile_when_keys_are_set(): void
    {
        config(['services.turnstile.site_key' => 'site-key', 'services.turnstile.secret_key' => 'secret']);
        $form = ['name' => 'Asha', 'phone' => '9876543210', 'needs' => ['SEO'], 'goal' => 'More leads', 'consent' => '1', 'cf-turnstile-response' => 'token'];
        $this->get(route('enquiry.form'))->assertOk()->assertSee('data-sitekey="site-key"', false);

        $answer = Http::response(['success' => false]);
        Http::fake(['challenges.cloudflare.com/*' => function () use (&$answer) {
            return $answer;
        }]);
        $this->from(route('enquiry.form'))->post(route('enquiry.submit'), $form)->assertSessionHasErrors('turnstile');
        $this->assertSame(0, Lead::count());

        $answer = Http::response(['success' => true]);
        $this->post(route('enquiry.submit'), $form)->assertRedirect(route('enquiry.thanks'));
        $this->assertSame(1, Lead::count());
        Http::assertSent(fn ($request) => $request['secret'] === 'secret' && $request['response'] === 'token');

        // Cloudflare down: the enquiry still goes through
        $answer = Http::response('oops', 500);
        $this->post(route('enquiry.submit'), ['phone' => '9123456780'] + $form)->assertRedirect(route('enquiry.thanks'));
        $this->assertSame(2, Lead::count());
    }

    public function test_leads_are_deleted_two_years_after_the_last_enquiry(): void
    {
        $this->travelTo(now()->subYears(2)->subMonth());
        $old = $this->lead($this->sam, '9000000001', 'Old');
        LeadFollowUp::create(['lead_id' => $old->id, 'type' => 'call', 'due_at' => now()->addDay(), 'assigned_to' => $this->sam->id]);
        $old->log('note', 'Called, will think');
        $oldRepeated = $this->lead($this->sam, '9000000002', 'Old but enquired again');
        $client = $this->lead($this->sam, '9000000003', 'Became a client', 'won');
        $lost = $this->lead($this->sam, '9000000004', 'Old lost', 'lost');
        $oldRepeat = $this->lead($this->sam, '9000000001', 'Old repeat');
        $this->travelBack();
        $newRepeat = $this->lead($this->sam, '9000000002', 'Repeat this year');
        $fresh = $this->lead($this->sam, '9000000005', 'Fresh');

        $this->assertSame(3, LeadIntake::deleteOld()); // Old + its repeat + Old lost
        $this->assertSame([$oldRepeated->id, $client->id, $newRepeat->id, $fresh->id], Lead::orderBy('id')->pluck('id')->all());
        $this->assertSame(0, LeadFollowUp::where('lead_id', $old->id)->count());
        $this->assertSame(0, \App\Models\LeadActivity::where('lead_id', $old->id)->count());
        $this->artisan('crm:delete-old')->expectsOutput('0 old lead(s) deleted.')->assertExitCode(0);
        $this->assertNull(Lead::find($oldRepeat->id));
        $this->assertNull(Lead::find($lost->id));
    }

    public function test_menu_badges(): void
    {
        $this->lead($this->sam, '9000000001');
        $items = collect(\App\Support\Navigation::items($this->sam))->keyBy('route');
        $this->assertSame(['My Leads', 1], [$items['crm.leads.index']['label'], $items['crm.leads.index']['badge']]);
    }
}
