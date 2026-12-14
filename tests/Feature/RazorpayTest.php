<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\User;
use App\Support\OnlinePay;
use App\Support\Razorpay;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/** Bills paid online with Razorpay: signed pay page, order, checkout answer, webhook, once only */
class RazorpayTest extends TestCase
{
    use RefreshDatabase;

    private Invoice $bill;

    private User $admin;

    /** What Razorpay says about payments, by id */
    private array $payments = [];

    private array $orders = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.razorpay' => ['key_id' => 'rzp_test_KEY', 'key_secret' => 'secret', 'webhook_secret' => 'hook-secret', 'api' => 'https://rzp.test/v1']]);
        $this->admin = User::factory()->create(['role' => Role::Admin]);
        $client = Client::create(['name' => 'Sunrise Yoga', 'phone' => '9822233344']);
        $this->bill = Invoice::create(['client_id' => $client->id, 'invoice_date' => '2026-12-01', 'due_date' => '2026-12-05', 'sent_at' => now(),
            'items' => [['name' => 'Growth package', 'qty' => 1, 'rate' => 15000, 'kind' => 'package']]]);
        Http::fake(function (Request $request) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            return match (true) {
                $path === '/v1/orders' && $request->method() === 'GET' => Http::response(['count' => 0, 'items' => []]),
                $path === '/v1/orders' => Http::response($this->orders['order_1'] = ['id' => 'order_1', 'amount' => $request['amount'], 'notes' => $request['notes']]),
                str_starts_with($path, '/v1/orders/') => Http::response($this->orders[basename($path)] ?? [], isset($this->orders[basename($path)]) ? 200 : 404),
                str_starts_with($path, '/v1/payments/') => Http::response($this->payments[basename($path)] ?? [], isset($this->payments[basename($path)]) ? 200 : 404),
                default => Http::response([], 404),
            };
        });
    }

    public function test_client_pays_the_bill_on_the_signed_page_and_gets_one_receipt(): void
    {
        $url = OnlinePay::url($this->bill, admin: true);
        $this->get(route('pay.show', $this->bill))->assertForbidden(); // unsigned link
        $this->get($url)->assertOk()->assertSee('₹15,000')->assertSee('Test mode')->assertSee('UPI: no extra charge');

        $page = $this->get($url)->viewData('orderUrl');
        $order = $this->postJson($page)->assertOk()->json();
        $this->assertSame(['id' => 'order_1', 'amount' => 1500000], $order);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/orders') && $r['notes']['app'] === 'workflow' && $r['notes']['invoice_id'] === (string) $this->bill->id);

        // card payment: Razorpay adds the convenience fee on top; only the bill amount counts
        $this->payments['pay_1'] = ['id' => 'pay_1', 'status' => 'captured', 'order_id' => 'order_1', 'method' => 'card', 'amount' => 1535400, 'fee' => 35400];
        $done = $this->get($url)->viewData('doneUrl');
        $answer = ['razorpay_order_id' => 'order_1', 'razorpay_payment_id' => 'pay_1', 'razorpay_signature' => hash_hmac('sha256', 'order_1|pay_1', 'secret')];
        $this->postJson($done, ['razorpay_signature' => 'forged'] + $answer)->assertStatus(422);
        $this->postJson($done, $answer)->assertOk()->assertJsonFragment(['paid' => true]);

        $receipt = Payment::sole();
        $this->assertSame([15000, 'Razorpay · Card', 'pay_1', 'Razorpay (test)'], [$receipt->amount, $receipt->method, $receipt->gateway_ref, $receipt->deposited_to]);
        $this->assertNotNull($this->bill->fresh()->paid_at);
        $this->assertSame(1, $this->admin->notifications()->count());

        // the webhook for the same payment saves nothing new
        $this->webhook('payment.captured', ['id' => 'pay_1', 'notes' => ['app' => 'workflow']])->assertOk();
        $this->assertSame(1, Payment::count());
        $this->get($url)->assertSee('fully paid');
        $this->assertNull(OnlinePay::url($this->bill->fresh(), admin: true));
    }

    public function test_webhook_saves_the_payment_when_the_browser_never_came_back(): void
    {
        $this->orders['order_9'] = ['id' => 'order_9', 'amount' => 500000, 'notes' => ['app' => 'workflow', 'invoice_id' => (string) $this->bill->id]];
        $this->payments['pay_9'] = ['id' => 'pay_9', 'status' => 'captured', 'order_id' => 'order_9', 'method' => 'upi'];

        $this->call('POST', '/webhooks/razorpay', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_RAZORPAY_SIGNATURE' => 'bad'], '{}')->assertStatus(401);
        $this->webhook('payment.captured', ['id' => 'pay_9', 'notes' => ['app' => 'workflow']])->assertOk();

        $this->assertSame([5000, 'Razorpay · UPI'], [Payment::sole()->amount, Payment::sole()->method]);
        $this->assertSame(10000, $this->bill->fresh()->load('payments')->due());
    }

    public function test_other_businesses_payments_on_the_same_account_are_ignored(): void
    {
        $this->orders['order_x'] = ['id' => 'order_x', 'amount' => 99900, 'notes' => ['invoice_id' => (string) $this->bill->id]]; // not made by this app
        $this->payments['pay_x'] = ['id' => 'pay_x', 'status' => 'captured', 'order_id' => 'order_x', 'method' => 'upi', 'notes' => []];

        $this->webhook('payment.captured', ['id' => 'pay_x', 'notes' => []])->assertOk();
        $this->assertNull(Razorpay::record('pay_x'));
        $this->assertSame(0, Payment::count());
    }

    public function test_pay_buttons_only_for_a_sent_bill_with_money_due(): void
    {
        $customer = User::factory()->create(['role' => Role::Client, 'client_id' => $this->bill->client_id]);
        // test keys: clients do not see it, the Admin's bill page does
        $this->actingAs($customer)->get(route('dashboard'))->assertDontSee('Pay ₹15,000 online');
        $this->actingAs($this->admin)->get(route('admin.billing.show', $this->bill))->assertSee('Pay online');

        config(['services.razorpay.key_id' => 'rzp_live_KEY']);
        $this->actingAs($customer)->get(route('dashboard'))->assertSee('Pay ₹15,000 online');
        $this->get(route('my.invoice', $this->bill))->assertSee('Pay online');

        $this->bill->update(['sent_at' => null]);
        $this->assertNull(OnlinePay::url($this->bill, admin: true));
        $this->get(URL::signedRoute('pay.show', $this->bill))->assertNotFound();

        config(['services.razorpay.key_id' => null]); // not set up: no buttons at all
        $this->bill->update(['sent_at' => now()]);
        $this->assertNull(OnlinePay::url($this->bill, admin: true));
    }

    public function test_admin_sees_payments_settings_and_checks_the_keys(): void
    {
        config(['services.razorpay.key_secret' => 'zz-hidden-123', 'services.razorpay.webhook_secret' => 'zz-hidden-456']);
        $this->actingAs($this->admin)->get(route('admin.payments.index'))->assertOk()
            ->assertSee('Test mode')->assertSee('rzp_test_KEY')->assertDontSee('zz-hidden-123')->assertDontSee('zz-hidden-456')->assertSee('/webhooks/razorpay')->assertSee('No online payments yet');
        $this->from(route('admin.payments.index'))->post(route('admin.payments.check'))->assertSessionHas('status');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/v1/orders?count=1'));

        config(['services.razorpay.key_id' => null]);
        $this->get(route('admin.payments.index'))->assertSee('Off: no Cashfree or Razorpay keys');
        $sales = User::factory()->create(['role' => Role::Manager]);
        $this->actingAs($sales)->get(route('admin.payments.index'))->assertForbidden();
    }

    private function webhook(string $event, array $payment): \Illuminate\Testing\TestResponse
    {
        $body = json_encode(['event' => $event, 'payload' => ['payment' => ['entity' => $payment]]]);

        return $this->call('POST', '/webhooks/razorpay', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_RAZORPAY_SIGNATURE' => hash_hmac('sha256', $body, 'hook-secret'),
        ], $body);
    }
}
