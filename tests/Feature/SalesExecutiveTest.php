<?php

namespace Tests\Feature;

use App\Enums\CalendarStatus;
use App\Enums\Permission;
use App\Enums\Role;
use App\Models\Calendar;
use App\Models\ChatMessage;
use App\Models\Client;
use App\Models\User;
use App\Support\Navigation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** CRM step 1: the Sales Executive role, CRM permissions, and the fence around content pages */
class SalesExecutiveTest extends TestCase
{
    use RefreshDatabase;

    private User $sales;

    private User $admin;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sales = User::factory()->create(['role' => Role::SalesExecutive, 'name' => 'Sam Sales']);
        $this->admin = User::factory()->create(['role' => Role::Admin]);
        $this->client = Client::create(['name' => 'Acme']);
    }

    public function test_default_crm_permissions(): void
    {
        $manager = User::factory()->create(['role' => Role::Manager]);
        $smm = User::factory()->create(['role' => Role::SocialMediaManager]);

        $this->assertTrue($this->sales->hasPermission(Permission::CrmAccess));
        $this->assertTrue($this->admin->hasPermission(Permission::CrmAccess));
        $this->assertFalse($manager->hasPermission(Permission::CrmAccess)); // Ops Manager is not used for the CRM
        $this->assertFalse($smm->hasPermission(Permission::CrmAccess));
        $this->assertSame([], DB::table('role_permissions')->where('role', 'manager')->where('permission', 'like', 'crm%')->pluck('permission')->all());
        $this->assertSame('Sales Executive', Role::SalesExecutive->label());
    }

    public function test_sales_executive_never_gets_content_permissions_even_if_stored(): void
    {
        DB::table('role_permissions')->insert(['role' => 'sales_executive', 'permission' => 'manage_calendars']);
        DB::table('user_permissions')->insert(['user_id' => $this->sales->id, 'permission' => 'whatsapp_chat']);
        $sales = $this->sales->fresh();

        $this->assertFalse($sales->hasPermission(Permission::ManageCalendars));
        $this->assertFalse($sales->hasPermission(Permission::WhatsAppChat));
        $this->assertFalse(User::withPermission(Permission::ManageCalendars)->contains('id', $sales->id));
        $this->assertFalse($sales->canSeeBrand($this->client->id));
    }

    public function test_sales_executive_is_blocked_from_content_and_admin_pages(): void
    {
        $calendar = Calendar::create(['client_id' => $this->client->id, 'month' => '2026-12-01', 'created_by' => $this->admin->id, 'status' => CalendarStatus::ClientApproved]);
        $blocked = ['/calendars', "/calendars/{$calendar->id}", '/tasks', '/contents', '/schedule', '/assets', '/quick-post',
            '/reports/monthly', '/reports/leads', '/clients', '/leads', '/meta-leads', '/comments', '/reviews', '/gbp-posts',
            '/campaigns', '/whatsapp', '/admin/users', '/admin/roles', '/admin/billing', "/clients/{$this->client->id}/brief"];

        foreach ($blocked as $url) {
            $this->actingAs($this->sales)->get($url)->assertForbidden();
        }
        $this->actingAs($this->sales)->post('/calendars', ['client_id' => $this->client->id, 'month' => '2026-12'])->assertForbidden();
        $this->assertSame(1, Calendar::count());
    }

    public function test_sales_executive_opens_home_chat_leaderboard_and_profile(): void
    {
        foreach (['/dashboard', '/chat', '/leaderboard', '/profile', '/notifications'] as $url) {
            $this->actingAs($this->sales)->get($url)->assertOk();
        }
        $this->actingAs($this->sales)->post('/attendance/check-in')->assertRedirect();
        $this->actingAs($this->sales)->get('/enquiry')->assertOk(); // public pages stay open
    }

    /** ['' => ['Home', 'Chat'], 'Sales' => [...], 'Team' => ['Leaderboard']] */
    private function menu(User $user): array
    {
        return collect(Navigation::sections($user))->mapWithKeys(fn ($s) => [$s['name'] => collect($s['items'])->pluck('label')->all()])->all();
    }

    public function test_menu_and_phone_bar_before_the_crm_pages_exist(): void
    {
        // No links to pages that are not built yet: no Sales section, no content pages
        $this->assertSame(['' => ['Home', 'Chat'], 'Team' => ['Leaderboard']], $this->menu($this->sales));
        $this->assertSame(['Home', 'Chat'], collect(Navigation::primary($this->sales))->pluck('label')->all());

        $smm = User::factory()->create(['role' => Role::SocialMediaManager]); // others unchanged
        $this->assertContains('calendars.index', collect(Navigation::items($smm))->pluck('route'));
    }

    public function test_menu_and_phone_bar_once_the_crm_pages_exist(): void
    {
        Route::middleware('auth')->get('/crm/leads', fn () => 'leads')->name('crm.leads.index');
        Route::middleware('auth')->get('/crm/follow-ups', fn () => 'follow-ups')->name('crm.follow-ups.index');
        Route::getRoutes()->refreshNameLookups();

        $this->assertSame(['' => ['Home', 'Chat'], 'Sales' => ['My Leads', 'Follow-ups'], 'Team' => ['Leaderboard']], $this->menu($this->sales));
        $this->assertSame(['Home', 'My Leads', 'Follow-ups', 'Chat'], collect(Navigation::primary($this->sales))->pluck('label')->all());

        // Only the Sales Executive gets "My Leads": Admin keeps Sales > Leads, WhatsApp
        $this->assertSame(['Leads', 'WhatsApp'], $this->menu($this->admin)['Sales']);
    }

    public function test_chat_only_the_all_team_group(): void
    {
        $this->assertSame(['team'], array_keys(ChatMessage::roomsFor($this->sales)));
        $this->assertTrue(ChatMessage::canAccess($this->sales, 'team'));
        $this->assertFalse(ChatMessage::canAccess($this->sales, 'client:'.$this->client->id));
        $this->assertFalse(ChatMessage::canAccess($this->sales, 'internal:'.$this->client->id));
        $this->assertTrue(ChatMessage::membersOf('team')->contains('id', $this->sales->id));
        $this->assertFalse(ChatMessage::membersOf('client:'.$this->client->id)->contains('id', $this->sales->id));
        $this->actingAs($this->sales)->getJson('/chat/client:'.$this->client->id.'/messages')->assertForbidden();
    }

    public function test_roles_and_users_pages_give_sales_only_crm_permissions(): void
    {
        $this->actingAs($this->admin)->get('/admin/roles')->assertOk()->assertSee('Sales Executive');
        $this->actingAs($this->admin)->put('/admin/roles', ['grant' => [
            'sales_executive' => ['crm_access', 'manage_calendars', 'whatsapp_chat'],
        ]])->assertSessionHasNoErrors();
        $this->assertSame(['crm_access'], DB::table('role_permissions')->where('role', 'sales_executive')->pluck('permission')->all());

        DB::table('role_permissions')->where('role', 'sales_executive')->delete(); // so it can be given as an extra
        $this->actingAs($this->admin)->get("/admin/users/{$this->sales->id}/edit")->assertOk()
            ->assertSee('CRM: work on own leads')->assertDontSee('Create / edit / submit content calendars');
        $this->actingAs($this->admin)->put("/admin/users/{$this->sales->id}", [
            'name' => 'Sam Sales', 'email' => $this->sales->email, 'role' => 'sales_executive', 'is_active' => '1',
            'extra_permissions' => ['assign_tasks', 'crm_access'], 'brands' => [$this->client->id],
        ])->assertSessionHasNoErrors();
        $this->assertSame(['crm_access'], $this->sales->fresh()->extraPermissions());
        $this->assertSame(0, $this->sales->brands()->count());
    }

    public function test_admin_can_create_a_sales_executive(): void
    {
        $this->actingAs($this->admin)->post('/admin/users', [
            'name' => 'New Sales', 'email' => 'sales@workflow.test', 'role' => 'sales_executive',
            'password' => 'password123', 'password_confirmation' => 'password123', 'is_active' => '1',
        ])->assertRedirect('/admin/users');

        $this->assertSame(Role::SalesExecutive, User::where('email', 'sales@workflow.test')->first()->role);
    }
}
