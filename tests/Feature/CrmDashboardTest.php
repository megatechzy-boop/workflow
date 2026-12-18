<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Lead;
use App\Models\LeadFollowUp;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Sales > Dashboard: own numbers for a Sales Executive, everyone's (or one person's) for the Admin */
class CrmDashboardTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $sam;

    private User $tara;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => Role::Admin]);
        $this->sam = User::factory()->create(['role' => Role::SalesExecutive, 'name' => 'Sam Rao']);
        $this->tara = User::factory()->create(['role' => Role::SalesExecutive, 'name' => 'Tara Shah']);
    }

    private function lead(User $to, string $phone, string $name, string $status = 'new', string $channel = 'website'): Lead
    {
        return Lead::create(['name' => $name, 'phone' => $phone, 'channel' => $channel, 'assigned_to' => $to->id, 'status' => $status,
            'won_at' => $status === 'won' ? now() : null]);
    }

    public function test_sales_executive_sees_only_their_own_leads(): void
    {
        $mine = $this->lead($this->sam, '9000000001', 'Ravi Kumar');
        $this->lead($this->sam, '9000000002', 'Won Deal', 'won', 'meta_ads');
        $this->lead($this->tara, '9000000003', 'Tara Lead');
        LeadFollowUp::create(['lead_id' => $mine->id, 'assigned_to' => $this->sam->id, 'created_by' => $this->sam->id,
            'due_at' => now()->subDay(), 'type' => 'call']);

        $this->actingAs($this->sam)->get(route('crm.dashboard'))->assertRedirect(route('dashboard')); // their Home
        $this->actingAs($this->sam)->get(route('dashboard'))->assertOk()
            ->assertSee('Welcome back, Sam')
            ->assertSee('Check in')
            ->assertSee('Ravi Kumar')
            ->assertDontSee('Tara Lead')
            ->assertSee('1 missed')
            ->assertSee('50% of new leads')
            ->assertSee('Meta ads')
            ->assertSee('1 follow-up is missed')
            ->assertDontSee('Money received')
            ->assertDontSee('Whole team');
    }

    public function test_admin_sees_everyone_and_can_pick_one_person(): void
    {
        $this->lead($this->sam, '9000000001', 'Ravi Kumar');
        $this->lead($this->tara, '9000000003', 'Tara Lead', 'proposal');

        $this->actingAs($this->admin)->get(route('crm.dashboard'))->assertOk()
            ->assertSee('Ravi Kumar')->assertSee('Tara Lead')->assertSee('Money received')->assertSee('Whole team');

        $this->actingAs($this->admin)->get(route('crm.dashboard', ['person' => $this->tara->id]))->assertOk()
            ->assertSee('Tara Lead')->assertDontSee('Ravi Kumar');

        $this->actingAs($this->admin)->get(route('crm.dashboard', ['stage' => 'proposal']))->assertOk()
            ->assertSee('Tara Lead')->assertDontSee('Ravi Kumar');
    }

    public function test_admin_home_has_overview_and_sales_tabs(): void
    {
        $this->lead($this->sam, '9000000001', 'Ravi Kumar');
        $this->lead($this->tara, '9000000003', 'Tara Lead', 'proposal');
        $sales = route('dashboard', ['tab' => 'sales']);

        $this->actingAs($this->admin)->get(route('dashboard'))->assertOk()
            ->assertSee('Needs you today')->assertSee($sales)->assertDontSee('Leads per day');

        // Stage links and the person filter stay on the Sales tab
        $this->actingAs($this->admin)->get($sales)->assertOk()
            ->assertSee('Leads per day')->assertSee('Ravi Kumar')->assertDontSee('Needs you today')
            ->assertSee('name="tab" value="sales"', false)
            ->assertSee(route('dashboard', ['tab' => 'sales', 'stage' => 'proposal']));
        $this->actingAs($this->admin)->get(route('dashboard', ['tab' => 'sales', 'person' => $this->tara->id]))->assertOk()
            ->assertSee('Tara Lead')->assertDontSee('Ravi Kumar');

        // Only the Admin has the tabs
        $designer = User::factory()->create(['role' => Role::GraphicDesigner]);
        $this->actingAs($designer)->get($sales)->assertOk()->assertDontSee('Leads per day')->assertDontSee('tab=sales');
        $this->actingAs($this->sam)->get(route('dashboard'))->assertOk()->assertDontSee('tab=sales');
    }

    public function test_person_filter_is_ignored_for_a_sales_executive(): void
    {
        $this->lead($this->tara, '9000000003', 'Tara Lead');

        $this->actingAs($this->sam)->get(route('dashboard', ['person' => $this->tara->id]))->assertOk()->assertDontSee('Tara Lead');
    }

    public function test_others_cannot_open_it(): void
    {
        $designer = User::factory()->create(['role' => Role::GraphicDesigner]);
        $this->actingAs($designer)->get(route('crm.dashboard'))->assertForbidden();
    }
}
