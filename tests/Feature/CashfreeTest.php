<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\User;
use App\Support\Cashfree;
use App\Support\OnlinePay;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Bills paid online with Cashfree: order, coming back from its page, webhook, once only, test keys hidden from clients */
class CashfreeTest extends TestCase
{
    use RefreshDatabase;

    private Invoice $bill;

    private User $admin;

    /** What Cashfree says about an order, by order id */
    private array $orders = [];

    private array $payments = [];

    private int $keyStatus = 404;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.cashfree' => ['app_id' => 'LIVE123', 'secret' => 'zz-secret-789', 'api' => 'https://cf.test/pg'],
            'services.razorpay.key_id' => 'rzp_live_KEY', 'services.razorpay.key_secret' => 'secret']); // Cashfree wins
        $this->admin = User::factory()->create(['role' => Role::Admin]);
        $client = Client::create(['name' => 'Sunrise Yoga', 'phone' => '+91 98222 33344']);
        $this->bill = Invoice::create(['client_id' => $client->id, 'invoice_date' => '2026-12-01', 'due_date' => '2026-12-05', 'sent_at' => now(),
            'items' => [['name' => 'Growth package', 'qty' => 1, 'rate' => 15000, 'kind' => 'package']]]);
        Http::fake(function (Request $request) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            $id = explode('/', $path)[3] ?? '';

            return match (true) {
                $id === 'wf_key_check' => Http::response(['message' => 'authentication Failed'], $this->keyStatus),
                $path === '/pg/orders' => Http::response($this->orders[$request['order_id']] = ['order_id' => $request['order_id'],
                    'order_amount' => $request['order_amount'], 'order_status' => 'ACTIVE', 'payment_session_id' => 'session_1']),
                str_ends_with($path, '/payments') => Http::response($this->payments[$id] ?? []),
                isset($this->orders[$id]) => Http::response($this->orders[$id]),
                default => Http::response(['message' => 'Order not found'], 404),
            };
        });
    }

    public function test_client_pays_on_cashfrees_page_and_gets_one_receipt(): void
    {
        $page = $this->get(OnlinePay::url($this->bill))->assertOk()->assertSee('₹15,000')->assertSee('sdk.cashfree.com')->assertDontSee('razorpay');
        $this->postJson($page->viewData('orderUrl'))->assertOk()->assertExactJson(['session' => 'session_1', 'mode' => 'production']);

        $sent = Http::recorded(fn (Request $r) => $r->method() === 'POST')->sole()[0];
        $this->assertSame([15000, '9822233344', 'LIVE123'], [$sent['order_amount'], $sent['customer_details']['customer_phone'], $sent->header('x-client-id')[0]]);
        $id = $sent['order_id'];
        $back = $sent['order_meta']['return_url'];

        // came back without paying
        $this->get($back)->assertOk()->assertSee('We have not received the payment yet')->assertSee('Pay ₹15,000');
        $this->assertSame(0, Payment::count());

        // a failed try, then paid by card with a fee on top: only the bill amount counts
        $this->orders[$id]['order_status'] = 'PAID';
        $this->payments[$id] = [['cf_payment_id' => '11', 'payment_status' => 'FAILED', 'payment_group' => 'upi'],
            ['cf_payment_id' => '12', 'payment_status' => 'SUCCESS', 'payment_group' => 'credit_card', 'payment_amount' => 15354]];
        $this->get($back)->assertOk()->assertSee('₹15,000 received')->assertSee('fully paid')->assertDontSee('We have not received');
        $receipt = Payment::sole();
        $this->assertSame([15000, 'Cashfree · Credit card', 'cf_12', 'Cashfree'], [$receipt->amount, $receipt->method, $receipt->gateway_ref, $receipt->deposited_to]);
        $this->assertNotNull($this->bill->fresh()->paid_at);

        // opened again + the webhook: nothing new
        $this->get($back)->assertOk();
        $this->webhook($id)->assertOk();
        $this->assertSame([1, 1], [Payment::count(), $this->admin->notifications()->count()]);
        $this->assertNull(OnlinePay::url($this->bill->fresh()));
    }

    public function test_webhook_saves_the_payment_when_the_browser_never_came_back(): void
    {
        $id = "wf_{$this->bill->id}_abcdefghijkl";
        $this->orders[$id] = ['order_amount' => 5000.00, 'order_status' => 'PAID'];
        $this->payments[$id] = [['cf_payment_id' => 99, 'payment_status' => 'SUCCESS', 'payment_group' => 'upi']];

        $this->webhook($id, 'forged')->assertStatus(401);
        $this->assertSame(0, Payment::count());
        $this->webhook($id)->assertOk();
        $this->assertSame([5000, 'Cashfree · UPI'], [Payment::sole()->amount, Payment::sole()->method]);
        $this->assertSame(10000, $this->bill->fresh()->load('payments')->due());

        // payments from elsewhere on the account (payment links) are not ours
        $this->webhook('link_778')->assertOk();
        $this->assertNull(Cashfree::record("wf_999_abcdefghijkl"));
        $this->assertSame(1, Payment::count());
    }

    public function test_test_keys_show_the_button_only_to_the_admin(): void
    {
        $customer = User::factory()->create(['role' => Role::Client, 'client_id' => $this->bill->client_id]);
        $this->actingAs($customer)->get(route('dashboard'))->assertSee('Pay ₹15,000 online');

        config(['services.cashfree.app_id' => 'TEST123']);
        $this->get(route('dashboard'))->assertDontSee('Pay ₹15,000 online');
        $this->get(route('my.invoice', $this->bill))->assertDontSee('Pay online');
        $this->actingAs($this->admin)->get(route('admin.billing.show', $this->bill))->assertSee('Pay online');
        $this->postJson($this->get(OnlinePay::url($this->bill, admin: true))->assertSee('Test mode')->viewData('orderUrl'))->assertJsonFragment(['mode' => 'sandbox']);
    }

    public function test_admin_checks_the_keys_in_settings(): void
    {
        $page = route('admin.payments.index');
        $this->actingAs($this->admin)->get($page)->assertOk()->assertSee('with Cashfree')->assertSee('Live')->assertSee('LIVE123')->assertDontSee('zz-secret-789');
        $this->from($page)->post(route('admin.payments.check'))->assertSessionHas('status', 'The keys work: Cashfree answered.');
        $this->keyStatus = 401;
        $this->post(route('admin.payments.check'))->assertSessionHas('error', 'Cashfree: authentication Failed');
    }

    private function webhook(string $orderId, ?string $signature = null): \Illuminate\Testing\TestResponse
    {
        $body = json_encode(['type' => 'PAYMENT_SUCCESS_WEBHOOK', 'data' => ['order' => ['order_id' => $orderId]]]);

        return $this->call('POST', '/webhooks/cashfree', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_WEBHOOK_TIMESTAMP' => '1797227000',
            'HTTP_X_WEBHOOK_SIGNATURE' => $signature ?? base64_encode(hash_hmac('sha256', '1797227000'.$body, 'zz-secret-789', true)),
        ], $body);
    }
}
