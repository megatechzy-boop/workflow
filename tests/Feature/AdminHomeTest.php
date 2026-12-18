<?php

namespace Tests\Feature;

use App\Enums\CalendarStatus;
use App\Enums\Role;
use App\Models\Attendance;
use App\Models\Calendar;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminHomeTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Client $acme;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-18 11:00'); // a Friday
        $this->admin = User::factory()->create(['role' => Role::Admin, 'name' => 'Boss']);
        $this->acme = Client::create(['name' => 'Acme']);
    }

    private function bill(array $data): Invoice
    {
        return Invoice::create($data + ['client_id' => $this->acme->id, 'invoice_date' => '2026-12-01', 'due_date' => '2026-12-05', 'gst_rate' => 0,
            'items' => [['name' => 'Package', 'qty' => 1, 'rate' => 10000]], 'sent_at' => now()]);
    }

    public function test_empty_home_says_all_clear(): void
    {
        $this->actingAs($this->admin)->get('/dashboard')->assertOk()
            ->assertSee('All clear')->assertSee('All paid')->assertSee('No payment is pending')->assertDontSee('Your role');
    }

    public function test_money_counts_only_sent_unpaid_bills(): void
    {
        $part = $this->bill([]);
        $part->payments()->create(['date' => '2026-12-10', 'method' => 'UPI', 'amount' => 4000]);
        $this->bill(['due_date' => '2026-12-25', 'items' => [['name' => 'Website', 'qty' => 1, 'rate' => 2500]]]);
        $this->bill(['sent_at' => null, 'items' => [['name' => 'Draft', 'qty' => 1, 'rate' => 70000]]]); // not sent yet
        $this->bill(['carried_to_id' => $part->id, 'items' => [['name' => 'Old', 'qty' => 1, 'rate' => 90000]]]); // moved into a later bill

        $this->actingAs($this->admin)->get('/dashboard')->assertOk()
            ->assertViewHas('pending', 8500)->assertViewHas('overdue', 1)->assertViewHas('received', 4000)
            ->assertViewHas('bills', fn ($b) => $b->count() === 2 && $b->first()->is($part))
            ->assertSee('13 days late')->assertSee('Due 25 Dec')->assertSee('Bills not sent yet');
    }

    public function test_needs_you_lists_only_what_is_pending(): void
    {
        $sales = User::factory()->create(['role' => Role::SalesExecutive]);
        $lead = fn (string $name, string $phone, array $more = []) => Lead::create(['name' => $name, 'phone' => $phone, 'needs' => [], 'goal' => 'x'])->forceFill($more)->save();
        $lead('No owner', '9999999991');
        $lead('Missed one', '9999999992', ['assigned_to' => $sales->id, 'next_follow_up_at' => '2026-12-17 10:00']);
        $lead('Later today', '9999999993', ['assigned_to' => $sales->id, 'next_follow_up_at' => '2026-12-18 17:00']);
        $lead('Lost one', '9999999994', ['status' => 'lost', 'next_follow_up_at' => '2026-12-17 10:00']);
        Calendar::create(['client_id' => $this->acme->id, 'month' => '2027-01-01', 'created_by' => $this->admin->id, 'status' => CalendarStatus::Submitted]);

        $page = $this->actingAs($this->admin)->get('/dashboard')->assertOk()->assertViewHas('missed', 1)->assertViewHas('dueToday', 1);
        $needs = $page->viewData('needs');
        $this->assertSame([['Calendars to approve', 'Acme', 1], ['Leads without a person', 'No owner', 1]], array_map(fn ($n) => array_slice($n, 0, 3), $needs));
        foreach ($needs as $row) {
            $this->get($row[4])->assertOk()->assertSee($row[1]); // each line opens the page that lists it
        }
    }

    public function test_team_today_shows_who_is_not_in_first(): void
    {
        $in = User::factory()->create(['role' => Role::GraphicDesigner, 'name' => 'Asha']);
        User::factory()->create(['role' => Role::VideoEditor, 'name' => 'Zoya']);
        User::factory()->create(['role' => Role::VideoEditor, 'name' => 'Gone', 'is_active' => false]);
        User::factory()->create(['role' => Role::Client, 'name' => 'Customer', 'client_id' => $this->acme->id]);
        Attendance::create(['user_id' => $in->id, 'date' => today(), 'status' => 'present', 'check_in_at' => '2026-12-18 10:05']);
        $team = fn () => array_map(fn ($r) => [$r['user']->name, $r['state']['text']], $this->actingAs($this->admin)->get('/dashboard')->assertOk()->viewData('team'));

        $this->assertSame([['Zoya', 'Not in yet'], ['Asha', 'In 10:05 AM']], $team());
        $this->travelTo('2026-12-20 11:00'); // Sunday
        $this->assertSame([['Asha', 'Sunday off'], ['Zoya', 'Sunday off']], $team());
    }

    public function test_brand_most_behind_comes_first(): void
    {
        foreach (['Busy' => ['2026-12-21', '2026-12-22', '2026-12-23'], 'Behind' => ['2026-12-10']] as $name => $dates) {
            $calendar = Calendar::create(['client_id' => Client::create(['name' => $name])->id, 'month' => '2026-12-01', 'created_by' => $this->admin->id, 'status' => CalendarStatus::ClientApproved]);
            foreach ($dates as $date) {
                $calendar->items()->create(['post_date' => $date, 'post_types' => ['instagram_post']]);
            }
        }

        $page = $this->actingAs($this->admin)->get('/dashboard')->assertOk()->assertSee('1 behind');
        $this->assertSame(['Behind', 'Busy'], array_column($page->viewData('brands'), 'name'));
    }

    public function test_ops_manager_keeps_the_old_home_without_money(): void
    {
        $this->bill([]);
        $this->actingAs(User::factory()->create(['role' => Role::Manager]))->get('/dashboard')->assertOk()
            ->assertSee('Posts this week')->assertDontSee('Payment pending')->assertDontSee('Pending bills')->assertDontSee('Team today');
    }
}
