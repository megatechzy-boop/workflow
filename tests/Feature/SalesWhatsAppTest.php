<?php

namespace Tests\Feature;

use App\Enums\Permission;
use App\Enums\Role;
use App\Models\Lead;
use App\Models\User;
use App\Models\WhatsAppChat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** One company number: a Sales Executive with the WhatsApp inbox sees only their own leads' chats, the Admin sees all */
class SalesWhatsAppTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $sam;

    private User $tara;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(); // never a real Meta call
        config(['services.meta.app_secret' => 'app-secret', 'services.whatsapp' => [
            'token' => 'wa-token', 'waba_id' => 'WABA1', 'phone_id' => 'PHONE1', 'verify_token' => 'verify-me',
        ]]);
        $this->admin = User::factory()->create(['role' => Role::Admin]);
        $this->sam = User::factory()->create(['role' => Role::SalesExecutive, 'name' => 'Sam']);
        $this->tara = User::factory()->create(['role' => Role::SalesExecutive, 'name' => 'Tara']);
        foreach ([$this->sam, $this->tara] as $u) {
            DB::table('user_permissions')->insert(['user_id' => $u->id, 'permission' => Permission::WhatsAppChat->value]);
        }
    }

    private function chatFor(User $owner, string $phone, string $name): WhatsAppChat
    {
        Lead::create(['name' => $name, 'phone' => $phone, 'channel' => 'manual', 'assigned_to' => $owner->id]);

        return WhatsAppChat::create(['wa_id' => '91'.$phone, 'name' => $name, 'last_message_at' => now()]);
    }

    public function test_each_sales_executive_sees_only_their_own_leads_chats_and_admin_sees_all(): void
    {
        $samChat = $this->chatFor($this->sam, '9000000001', 'Ravi Lead');
        $taraChat = $this->chatFor($this->tara, '9000000002', 'Meena Lead');
        $stranger = WhatsAppChat::create(['wa_id' => '919000000009', 'name' => 'Unknown Person', 'last_message_at' => now()]);

        $this->actingAs($this->sam)->get(route('whatsapp.index'))->assertOk()
            ->assertSee('Ravi Lead')->assertDontSee('Meena Lead')->assertDontSee('Unknown Person');
        $this->actingAs($this->sam)->get(route('whatsapp.show', $samChat))->assertOk();
        $this->actingAs($this->sam)->get(route('whatsapp.show', $taraChat))->assertNotFound();
        $this->actingAs($this->sam)->get(route('whatsapp.show', $stranger))->assertNotFound();
        $this->actingAs($this->sam)->post(route('whatsapp.send', $taraChat), ['text' => 'hi'])->assertNotFound();

        $this->actingAs($this->admin)->get(route('whatsapp.index'))->assertOk()
            ->assertSee('Ravi Lead')->assertSee('Meena Lead')->assertSee('Unknown Person');
    }

    public function test_without_the_permission_the_inbox_stays_closed_and_settings_never_open(): void
    {
        DB::table('user_permissions')->where('user_id', $this->tara->id)->delete();
        $this->actingAs($this->tara->fresh())->get(route('whatsapp.index'))->assertForbidden();
        $this->actingAs($this->sam)->get(route('admin.whatsapp.settings'))->assertForbidden();
        $this->actingAs($this->sam)->get('/dashboard')->assertSee(route('whatsapp.index')); // in Sam's menu
    }

    public function test_lead_button_and_new_whatsapp_only_for_own_leads(): void
    {
        $this->chatFor($this->tara, '9000000002', 'Meena Lead');
        $taraLead = Lead::where('name', 'Meena Lead')->first();

        $this->actingAs($this->sam)->get(route('whatsapp.lead', $taraLead))->assertNotFound();
        $this->actingAs($this->sam)->post(route('whatsapp.new'), ['number' => '9000000002', 'template' => 'x'])
            ->assertSessionHasErrors();
        $this->assertSame(1, WhatsAppChat::count());
    }

    public function test_a_new_message_alerts_only_the_lead_owner_among_sales(): void
    {
        $this->chatFor($this->sam, '9890840101', 'Riya');
        $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => 'WABA1', 'changes' => [['field' => 'messages', 'value' => [
            'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => 'PHONE1'],
            'contacts' => [['wa_id' => '919890840101', 'profile' => ['name' => 'Riya']]],
            'messages' => [['from' => '919890840101', 'id' => 'wamid.1', 'timestamp' => (string) time(), 'type' => 'text', 'text' => ['body' => 'Price?']]]]]]]]]);
        $this->call('POST', '/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'app-secret'),
        ], $body)->assertOk();

        $this->assertSame(1, $this->sam->notifications()->count());
        $this->assertSame(0, $this->tara->notifications()->count());
        $this->assertSame(1, $this->admin->notifications()->count());
    }
}
