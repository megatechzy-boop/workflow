<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Client;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LeadOnboardingTest extends TestCase
{
    use RefreshDatabase;

    private function enquiry(array $override = []): array
    {
        return $override + [
            'name' => 'Rohit', 'business' => 'Zen Clinic', 'phone' => '98765 43210',
            'needs' => ['Social Media Marketing', 'SEO'], 'goal' => 'More patients', 'budget' => '₹50,000+',
        ];
    }

    public function test_public_enquiry_creates_lead_for_a_sales_executive_and_tells_admin(): void
    {
        $admin = User::factory()->create(['role' => Role::Admin]);
        $sales = User::factory()->create(['role' => Role::SalesExecutive]);
        $manager = User::factory()->create(['role' => Role::Manager]);

        $this->get(route('enquiry.form'))->assertOk()->assertSee('What do you need help with?')->assertSee('Privacy Policy')
            ->assertDontSee('cf-turnstile'); // no Turnstile keys = no widget
        $this->post(route('enquiry.submit'), $this->enquiry(['consent' => '1']))->assertRedirect(route('enquiry.thanks'));

        $lead = Lead::sole();
        $this->assertTrue($lead->activities()->where('type', 'consent')->where('body', 'like', '%'.Lead::PRIVACY_VERSION.'%')->exists());
        $this->assertSame(['new', 'website', $sales->id], [$lead->status, $lead->channel, $lead->assigned_to]);
        $this->assertSame('919876543210', $lead->phoneDigits());
        $this->assertSame(1, $sales->notifications()->count());
        $this->assertSame(1, $admin->notifications()->count());
        $this->assertSame(0, $manager->notifications()->count()); // Ops Manager is not in the CRM
    }

    public function test_enquiry_needs_phone_and_ignores_bots(): void
    {
        $this->post(route('enquiry.submit'), $this->enquiry(['phone' => 'abc', 'consent' => '1']))->assertSessionHasErrors('phone');
        $this->post(route('enquiry.submit'), $this->enquiry())->assertSessionHasErrors('consent'); // DPDP: no tick, no lead
        $this->post(route('enquiry.submit'), $this->enquiry(['website' => 'http://spam']))->assertRedirect(route('enquiry.thanks'));
        $this->assertSame(0, Lead::count());
    }

    public function test_leads_page_and_convert_to_client(): void
    {
        $manager = User::factory()->create(['role' => Role::Manager]);
        $smm = User::factory()->create(['role' => Role::SocialMediaManager]);
        $lead = Lead::create($this->enquiry());

        $admin = User::factory()->create(['role' => Role::Admin]);
        $this->actingAs($smm)->get(route('leads.index'))->assertForbidden();
        $this->actingAs($admin)->get(route('leads.index'))->assertRedirect(route('crm.leads.index')); // old page => CRM list
        $this->actingAs($admin)->get(route('crm.leads.index'))->assertOk()->assertSee('Zen Clinic');

        $this->actingAs($manager)->post(route('leads.convert', $lead))->assertForbidden(); // Admin converts
        $this->actingAs($admin)->post(route('leads.convert', $lead))->assertRedirect();
        $this->assertSame('won', $lead->fresh()->status);
        $this->assertSame('Zen Clinic', $lead->fresh()->client->name);
    }

    public function test_onboarding_link_form_and_brief(): void
    {
        $manager = User::factory()->create(['role' => Role::Manager]);
        $smm = User::factory()->create(['role' => Role::SocialMediaManager]);
        $designer = User::factory()->create(['role' => Role::GraphicDesigner]);
        $client = Client::create(['name' => 'Acme']);

        $this->actingAs($manager)->post(route('clients.onboardingLink', $client));
        $token = $client->fresh()->onboarding_token;
        $this->assertSame(32, strlen($token));

        auth()->logout();
        $this->get(route('onboarding.form', 'wrong-token'))->assertNotFound();
        $this->get(route('onboarding.form', $token))->assertOk()->assertSee('Welcome, <strong>Acme</strong>', false);
        $this->post(route('onboarding.submit', $token), ['goals' => 'Double sales'])->assertSessionHasErrors('consent');
        $this->post(route('onboarding.submit', $token), [
            'goals' => 'Double sales', 'priority' => ['Generate Leads'], 'industry' => 'Healthcare', 'hc_format' => 'Online', 'consent' => '1',
        ])->assertRedirect(route('onboarding.thanks'));

        $client->refresh();
        $this->assertNotNull($client->onboarded_at);
        $this->assertSame(['Generate Leads'], $client->onboarding['priority']);
        $this->assertArrayNotHasKey('consent', $client->onboarding);

        $this->actingAs($smm)->get(route('clients.brief', $client))->assertOk()->assertSee('Double sales')->assertSee('Industry: Healthcare');
        $this->actingAs($designer)->get(route('clients.brief', $client))->assertForbidden();
    }
}
