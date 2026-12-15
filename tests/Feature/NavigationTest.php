<?php

namespace Tests\Feature;

use App\Enums\Permission;
use App\Enums\Role;
use App\Models\Client;
use App\Models\GbpLocation;
use App\Models\Lead;
use App\Models\User;
use App\Support\Navigation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Sidebar sections, the phone tab bar and the "More" sheet, per role */
class NavigationTest extends TestCase
{
    use RefreshDatabase;

    /** ['Sales' => ['Leads', 'WhatsApp'], 'Marketing' => ['Social Media' => [...], 'Meta Ads' => [...]], ...] */
    private function menu(User $user): array
    {
        return collect(Navigation::sections($user))->mapWithKeys(fn ($s) => [$s['name'] => count($s['subs']) > 1 || ! isset($s['subs'][''])
            ? collect($s['subs'])->map(fn ($items) => collect($items)->pluck('label')->all())->all()
            : collect($s['items'])->pluck('label')->all()])->all();
    }

    private function tabs(User $user): array
    {
        return collect(Navigation::primary($user))->pluck('label')->all();
    }

    private function make(Role $role, array $extra = []): User
    {
        return User::factory()->create(['role' => $role] + $extra);
    }

    public function test_admin_sees_every_section_in_order(): void
    {
        $admin = $this->make(Role::Admin);

        $this->assertSame([
            '' => ['Home', 'Chat'],
            'Sales' => ['Leads', 'Follow-ups', 'Documents', 'WhatsApp'],
            'Clients' => ['Clients', 'Reports'],
            'Content' => ['Calendars', 'Tasks', 'Approvals', 'Schedule', 'Assets'],
            'Marketing' => [
                'Social Media' => ['Comments', 'Meta leads', 'Reviews', 'GBP Posts', 'Review QR'],
                'Meta Ads' => ['Ads', 'Audiences', 'Pixel'],
            ],
            'Team' => ['Leaderboard', 'Attendance', 'Daily tasks'],
            'Accounts' => ['Billing', 'Packages', 'Salary', 'Expenses'],
            'Settings' => ['Users', 'Roles', 'Facebook / IG', 'Google Business', 'WhatsApp', 'Review templates', 'Problem log', 'Storage', 'Payments'],
        ], $this->menu($admin));
        $this->assertSame(['Home', 'Approvals', 'WhatsApp', 'Chat'], $this->tabs($admin));

        // every section has an icon
        foreach (Navigation::sections($admin) as $section) {
            $this->assertTrue($section['name'] === '' || filled($section['icon']), $section['name']);
        }
    }

    public function test_ops_manager_has_no_accounts_or_settings_and_whatsapp_in_the_tab_bar(): void
    {
        $ops = $this->make(Role::Manager);

        $this->assertSame(['', 'Sales', 'Clients', 'Content', 'Marketing', 'Team'], array_keys($this->menu($ops)));
        $this->assertSame(['WhatsApp'], $this->menu($ops)['Sales']); // the CRM is Admin + Sales Executives only
        $this->assertSame(['Leaderboard'], $this->menu($ops)['Team']);
        $this->assertSame(['Home', 'Approvals', 'WhatsApp', 'Chat'], $this->tabs($ops));

        // Without the WhatsApp inbox: no WhatsApp item, Schedule stays in the tab bar
        DB::table('role_permissions')->where('role', Role::Manager->value)->where('permission', Permission::WhatsAppChat->value)->delete();
        $ops = $this->make(Role::Manager);
        $this->assertArrayNotHasKey('Sales', $this->menu($ops));
        $this->assertSame(['Home', 'Schedule', 'Approvals', 'Chat'], $this->tabs($ops));
    }

    public function test_user_managers_get_users_in_settings(): void
    {
        $ops = $this->make(Role::Manager);
        DB::table('user_permissions')->insert(['user_id' => $ops->id, 'permission' => Permission::ManageUsers->value]);

        $this->assertSame(['Users'], $this->menu($ops)['Settings']); // Roles and the rest stay Admin only
        $this->assertSame(['Leaderboard'], $this->menu($ops)['Team']);
    }

    public function test_social_media_manager_gets_no_sales_section(): void
    {
        $smm = $this->make(Role::SocialMediaManager);

        $this->assertSame([
            '' => ['Home', 'Chat'],
            'Clients' => ['Reports'],
            'Content' => ['Calendars', 'Tasks', 'Approvals', 'Schedule', 'Assets'],
            'Marketing' => [
                'Social Media' => ['Comments', 'Meta leads', 'Reviews', 'GBP Posts', 'Review QR'],
                'Meta Ads' => ['Ads', 'Audiences', 'Pixel'],
            ],
            'Team' => ['Leaderboard'],
        ], $this->menu($smm));
        $this->assertSame(['Home', 'Schedule', 'Approvals', 'Chat'], $this->tabs($smm));

        // A permission given to one person adds its section
        DB::table('user_permissions')->insert(['user_id' => $smm->id, 'permission' => Permission::WhatsAppChat->value]);
        $this->assertSame(['WhatsApp'], $this->menu($smm->fresh())['Sales']);
        $this->assertSame(['Home', 'Schedule', 'Approvals', 'Chat'], $this->tabs($smm->fresh())); // tab bar change is for Admin / Ops only
    }

    public function test_designer_and_editor_see_only_their_work(): void
    {
        foreach ([Role::GraphicDesigner, Role::VideoEditor] as $role) {
            $member = $this->make($role);
            $this->assertSame([
                '' => ['Home', 'Chat'],
                'Content' => ['Calendars', 'My Tasks', 'Schedule', 'Assets'],
                'Team' => ['Leaderboard'],
            ], $this->menu($member), $role->value);
            $this->assertSame(['Home', 'Calendars', 'My Tasks', 'Chat'], $this->tabs($member));
        }
    }

    public function test_customer_menu_stays_as_it_was(): void
    {
        $client = Client::create(['name' => 'Acme']);
        $customer = $this->make(Role::Client, ['client_id' => $client->id]);

        $this->assertSame([
            '' => ['Home', 'Chat', 'Reports'],
            'Content' => ['Calendars', 'Approvals', 'Schedule', 'Assets'],
            'Social media' => ['Meta leads'],
        ], $this->menu($customer));
        $this->assertSame(['Home', 'Calendars', 'Approvals', 'Chat'], $this->tabs($customer));

        GbpLocation::create(['client_id' => $client->id, 'account_name' => 'accounts/1', 'location_name' => 'locations/1', 'title' => 'Acme']);
        $this->assertSame(['Home', 'Chat', 'Review QR', 'Reports'], $this->menu($customer)['']);
    }

    public function test_sidebar_shows_sections_keeps_the_open_one_open_and_counts_on_closed_ones(): void
    {
        $admin = $this->make(Role::Admin);
        Lead::create(['name' => 'New enquiry', 'phone' => '9999999999', 'needs' => [], 'goal' => 'More leads', 'status' => 'new']);

        $page = $this->actingAs($admin)->get('/dashboard')->assertOk();
        $page->assertSeeInOrder(['Sales', 'Leads', 'Follow-ups', 'Documents', 'WhatsApp', 'Clients', 'Reports', 'Content', 'Calendars', 'Marketing', 'Social Media', 'Comments',
            'Meta Ads', 'Ads', 'Team', 'Leaderboard', 'Accounts', 'Billing', 'Settings', 'Problem log']);
        $page->assertSee('<span x-show="!open" class="min-w-[20px] px-1.5 rounded-full bg-accent-500 text-white text-xs text-center" aria-label="1 waiting">1</span>', false);
        $this->assertSame(1, substr_count($page->getContent(), 'x-data="{ open: true }"')); // only the top items; Sales follows the saved choice

        $leads = $this->get('/crm/leads')->assertOk();
        $this->assertSame(2, substr_count($leads->getContent(), 'x-data="{ open: true }"')); // Sales holds the open page
        $leads->assertSee('aria-current="page"', false);
    }
}
