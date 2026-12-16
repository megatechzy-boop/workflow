<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Client;
use App\Models\ClientMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Settings > WhatsApp "Spend": Meta's pricing_analytics + the automatic client messages per client */
class WhatsAppSpendTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_sees_this_and_last_months_spend_and_messages_per_client(): void
    {
        $this->travelTo('2026-12-16 12:00:00');
        config(['services.meta.graph' => 'https://graph.facebook.com/v21.0', 'services.whatsapp' => [
            'token' => 'wa-token', 'waba_id' => 'WABA1', 'phone_id' => 'PHONE1', 'verify_token' => 'v',
        ]]);
        Http::fake(function (Request $request) {
            if (! str_contains($request->url(), 'pricing_analytics')) {
                return Http::response(str_contains($request->url(), 'message_templates') ? ['data' => []] : ['display_phone_number' => '+91 96999 37169']);
            }
            $december = str_contains(urldecode($request->url()), 'start('.strtotime('2026-12-01 00:00:00').')');

            return Http::response(['currency' => 'INR', 'pricing_analytics' => ['data' => [['data_points' => $december ? [
                ['start' => 1, 'end' => 2, 'pricing_category' => 'UTILITY', 'pricing_type' => 'REGULAR', 'volume' => 40, 'cost' => 4.6],
                ['start' => 2, 'end' => 3, 'pricing_category' => 'UTILITY', 'pricing_type' => 'REGULAR', 'volume' => 10, 'cost' => 1.15],
                ['start' => 2, 'end' => 3, 'pricing_category' => 'UTILITY', 'pricing_type' => 'FREE_CUSTOMER_SERVICE', 'volume' => 7, 'cost' => 0],
                ['start' => 3, 'end' => 4, 'pricing_category' => 'MARKETING', 'pricing_type' => 'REGULAR', 'volume' => 2, 'cost' => 1.6],
            ] : []]]]]);
        });
        $client = Client::create(['name' => 'Sunrise Yoga']);
        ClientMessage::query()->delete();
        foreach (['bill', 'report', 'approval', 'approval'] as $i => $kind) {
            ClientMessage::create(['client_id' => $client->id, 'kind' => $kind, 'key' => "k$i", 'status' => 'sent', 'sent_at' => now()]);
        }
        ClientMessage::create(['client_id' => $client->id, 'kind' => 'bill', 'key' => 'skip', 'status' => 'skipped']);

        $admin = User::factory()->create(['role' => Role::Admin]);
        $this->actingAs($admin)->get(route('admin.whatsapp.settings'))->assertOk()
            ->assertSeeInOrder(['Spend', 'December 2026', '₹7.35', '52 paid · 7 free', 'Marketing', '₹1.60', 'Utility', '50', '7', '₹5.75',
                'November 2026', '₹0.00', 'No messages yet.'])
            ->assertSeeInOrder(['Sunrise Yoga', '1 bill · 1 report · 2 approval', '4', '~₹0.46']); // 4 × (5.75 / 50)
    }

    public function test_no_spend_card_without_whatsapp(): void
    {
        $this->actingAs(User::factory()->create(['role' => Role::Admin]))->get(route('admin.whatsapp.settings'))->assertOk()->assertDontSee('Automatic messages to clients');
    }
}
