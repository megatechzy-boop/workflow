<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AuditOrder;
use App\Models\Lead;
use App\Models\Payment;
use App\Models\User;
use App\Support\LeadIntake;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** ₹499 Instagram audit: public form → CRM lead → Cashfree → paid + 48 hour deadline on the lead */
class AuditOrderTest extends TestCase
{
    use RefreshDatabase;

    private const THANKS = 'https://www.megatechzy.com/audit/thank-you.html';

    private User $admin;

    private User $sam;

    private User $tara;

    /** What Cashfree says about an order, by order id */
    private array $orders = [];

    private array $payments = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-21 10:00:00');
        config(['services.cashfree' => ['app_id' => 'LIVE123', 'secret' => 'zz-secret-789', 'api' => 'https://cf.test/pg']]);
        $this->admin = User::factory()->create(['role' => Role::Admin]);
        $this->sam = User::factory()->create(['role' => Role::SalesExecutive, 'name' => 'Sam']);
        $this->tara = User::factory()->create(['role' => Role::SalesExecutive, 'name' => 'Tara']);
        Http::fake(function (Request $request) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            $id = explode('/', $path)[3] ?? '';

            return match (true) {
                $path === '/pg/orders' => Http::response($this->orders[$request['order_id']] = ['order_id' => $request['order_id'],
                    'order_amount' => $request['order_amount'], 'order_status' => 'ACTIVE', 'payment_session_id' => 'session_1']),
                str_ends_with($path, '/payments') => Http::response($this->payments[$id] ?? []),
                isset($this->orders[$id]) => Http::response($this->orders[$id]),
                default => Http::response(['message' => 'Order not found'], 404),
            };
        });
    }

    public function test_form_makes_a_lead_and_the_payment_sets_the_deadline(): void
    {
        $this->get('/audit?utm_source=meta&utm_content=1D')->assertOk()->assertSee('value="1D"', false)->assertSee('₹499');
        $this->submit(['phone' => '+91 98222-33344', 'instagram' => 'https://www.instagram.com/Glow.Salon/?igsh=abc'])->assertRedirect();

        $order = AuditOrder::sole();
        $lead = $order->lead;
        $this->assertSame(['9822233344', 'glow.salon', '1D', 499, null], [$order->phone, $order->instagram, $order->ad, $order->amount, $order->paid_at]);
        $this->assertSame(['website', '₹499 audit · Reel 1', $this->sam->id, '₹5,000 - ₹10,000'], [$lead->channel, $lead->source_detail, $lead->assigned_to, $lead->budget]);
        $this->assertTrue($lead->activities()->where('type', 'consent')->exists());

        $this->get($this->payUrl($order))->assertOk()->assertSee('@glow.salon')->assertSee('Pay ₹499')->assertDontSee('Test mode')->assertDontSee('not confirmed yet');
        $this->postJson(URL::signedRoute('audit.checkout', $order))->assertOk()->assertExactJson(['session' => 'session_1', 'mode' => 'production']);
        $sent = Http::recorded(fn (Request $r) => $r->method() === 'POST')->sole()[0];
        $this->assertSame([499, '9822233344'], [$sent['order_amount'], $sent['customer_details']['customer_phone']]);
        $id = $sent['order_id'];
        $back = $sent['order_meta']['return_url'];

        // came back without paying
        $this->get($back)->assertOk()->assertSee('not confirmed yet')->assertSee('Pay ₹499');
        $this->assertNull($order->fresh()->paid_at);

        $this->markPaid($id);
        $this->get($back)->assertRedirect(self::THANKS);
        $order->refresh();
        $this->assertSame(['cf_77', 'Cashfree · UPI', '2026-12-23 10:00'], [$order->gateway_ref, $order->method, $order->due_at->format('Y-m-d H:i')]);
        $followUp = $lead->followUps()->sole();
        $this->assertSame(['2026-12-22 10:00', $this->sam->id], [$followUp->due_at->format('Y-m-d H:i'), $followUp->assigned_to]);

        // the webhook for the same payment changes nothing; told once; not a bill payment
        $this->webhook($id)->assertOk();
        $this->assertSame(1, $lead->followUps()->count());
        $this->assertSame(1, $this->sam->notifications()->where('data', 'like', '%audit paid%')->count());
        $this->assertSame(1, $this->admin->notifications()->where('data', 'like', '%audit paid%')->count());
        $this->assertSame(0, Payment::count());
        $this->postJson(URL::signedRoute('audit.checkout', $order))->assertStatus(422);

        $this->actingAs($this->sam)->get(route('crm.leads.show', $lead))->assertOk()->assertSee('send by 23 Dec, 10:00 am')->assertSee('Audit sent')->assertDontSee('Mark refunded');
        $this->actingAs($this->tara)->post(route('crm.audits.sent', $order))->assertForbidden();
        $this->actingAs($this->sam)->post(route('crm.audits.refunded', $order))->assertForbidden();
        $this->actingAs($this->sam)->post(route('crm.audits.sent', $order))->assertRedirect();
        $this->assertNotNull($order->fresh()->sent_at);
        $this->assertNotNull($followUp->fresh()->done_at);
    }

    public function test_webhook_marks_paid_when_the_browser_never_came_back_and_a_second_payment_is_reported(): void
    {
        $this->submit();
        $order = AuditOrder::sole();
        $first = "wfa_{$order->id}_abcdefghijkl";
        $second = "wfa_{$order->id}_mnopqrstuvwx";
        $this->markPaid($first, '1');
        $this->webhook($first)->assertOk();
        $this->assertNotNull($order->fresh()->paid_at);

        $this->markPaid($second, '2');
        $this->webhook($second)->assertOk();
        $this->webhook($second)->assertOk();
        $this->assertSame('cf_1', $order->fresh()->gateway_ref);
        $this->assertSame(1, $order->lead->activities()->where('body', 'like', 'Paid twice%')->count());
        $this->webhook('wfa_999_abcdefghijkl')->assertOk();

        // a smaller amount is not the price
        $this->submit(['phone' => '9822255566']);
        $other = AuditOrder::latest('id')->first();
        $this->markPaid("wfa_{$other->id}_abcdefghijkl", '3', 1);
        $this->webhook("wfa_{$other->id}_abcdefghijkl")->assertOk();
        $this->assertNull($other->fresh()->paid_at);
    }

    public function test_same_number_again_keeps_one_lead(): void
    {
        $this->submit();
        $this->submit(['instagram' => '@fixed_id', 'ad' => '']);
        $this->assertSame([1, 1], [Lead::count(), AuditOrder::count()]);
        $this->assertSame(['fixed_id', '1D'], [AuditOrder::sole()->instagram, AuditOrder::sole()->ad]);

        // days later: a repeat enquiry, its audit is on the first lead
        $this->travel(3)->days();
        $this->submit(['ad' => '2E']);
        $this->assertSame([2, 2], [Lead::count(), AuditOrder::count()]);
        $this->assertSame(2, Lead::primary()->sole()->audits()->count());
    }

    public function test_no_robot_check_stops_a_buyer_and_no_welcome_message_goes(): void
    {
        config(['services.turnstile.site_key' => 'site-key', 'services.turnstile.secret_key' => 'secret',
            'services.whatsapp' => ['token' => 't', 'waba_id' => '1', 'phone_id' => '2'] + (array) config('services.whatsapp')]);
        $this->get('/audit')->assertOk()->assertDontSee('cf-turnstile');
        $this->submit()->assertSessionHasNoErrors()->assertRedirect($this->payUrl(AuditOrder::sole()));
        Http::assertNothingSent(); // not even a look for the welcome template
    }

    public function test_wrong_details_are_refused(): void
    {
        $this->submit(['phone' => '12345', 'instagram' => 'my salon!', 'consent' => null, 'budget' => 'x'])->assertSessionHasErrors(['phone', 'instagram', 'consent', 'budget']);
        $this->submit(['phone' => ['x'], 'instagram' => ['y']])->assertSessionHasErrors(['phone', 'instagram']);
        $this->submit(['website' => 'spam'])->assertRedirect(route('audit.form'));
        $this->assertSame(0, Lead::count());
        $this->submit();
        $this->get('/audit/'.AuditOrder::sole()->id)->assertForbidden(); // not guessable
        $this->post('/audit/'.AuditOrder::sole()->id.'/checkout')->assertForbidden();
    }

    public function test_without_live_keys_the_lead_is_kept_but_nobody_can_pay(): void
    {
        config(['services.cashfree.app_id' => 'TEST123']);
        $this->submit();
        $order = AuditOrder::sole();
        $this->get($this->payUrl($order))->assertSee('Test mode')->assertSee('Pay ₹499');
        $this->app['env'] = 'production';
        $this->get($this->payUrl($order))->assertOk()->assertSee('Online payment is not available')->assertDontSee('Pay ₹499');
        $this->app['env'] = 'testing';
        config(['services.cashfree.app_id' => null]);
        $this->postJson(URL::signedRoute('audit.checkout', $order))->assertNotFound();
    }

    public function test_leads_list_filters_audits_and_counts_per_ad(): void
    {
        $this->actingAs($this->admin)->get(route('crm.leads.index'))->assertOk()->assertDontSee('₹499 audit');
        auth()->logout();
        $this->submit(['name' => 'Paid Person']);
        $paid = AuditOrder::sole();
        $this->markPaid("wfa_{$paid->id}_abcdefghijkl");
        $this->webhook("wfa_{$paid->id}_abcdefghijkl");
        $this->submit(['name' => 'Unpaid Person', 'phone' => '9822255566']);

        $this->actingAs($this->admin)->get(route('crm.leads.index', ['audit' => 'to_send']))->assertSee('Paid Person')->assertDontSee('Unpaid Person');
        $page = $this->get(route('crm.leads.index', ['audit' => 'unpaid']))->assertSee('Unpaid Person')->assertSee('Audit not paid')->assertSee('which ad brings buyers');
        $this->assertSame([2, 1], [(int) $page->viewData('auditAds')[0]->forms, (int) $page->viewData('auditAds')[0]->paid]);

        $this->travel(49)->hours();
        $this->get(route('crm.leads.index'))->assertSee('audit late');
        $this->post(route('crm.audits.refunded', $paid))->assertRedirect();
        $this->get(route('crm.leads.show', $paid->lead))->assertSee('Audit refunded')->assertDontSee('>Audit sent<', false);
        $this->get($this->payUrl($paid))->assertOk()->assertDontSee('Pay ₹499');
    }

    public function test_old_leads_go_but_a_paid_audit_stays_without_personal_details(): void
    {
        $this->submit();
        $this->submit(['phone' => '9822255566']);
        [$paid, $unpaid] = AuditOrder::orderBy('id')->get();
        $this->markPaid("wfa_{$paid->id}_abcdefghijkl");
        $this->webhook("wfa_{$paid->id}_abcdefghijkl");
        $this->travel(3)->years();
        $this->assertSame(2, LeadIntake::deleteOld());
        $left = AuditOrder::sole();
        $this->assertSame([$paid->id, null, 'Deleted', '', '', 'cf_77'], [$left->id, $left->lead_id, $left->name, $left->phone, $left->instagram, $left->gateway_ref]);
    }

    private function submit(array $data = []): TestResponse
    {
        return $this->post('/audit', $data + ['name' => 'Asha', 'phone' => '9822233344', 'instagram' => 'glow.salon', 'business_type' => 'Salon',
            'budget' => '₹5,000 - ₹10,000', 'timeline' => 'Right away', 'consent' => '1', 'ad' => '1D']);
    }

    private function payUrl(AuditOrder $order): string
    {
        return URL::signedRoute('audit.pay', $order);
    }

    private function markPaid(string $id, string $ref = '77', int $amount = 499): void
    {
        $this->orders[$id] = ['order_amount' => $amount, 'order_status' => 'PAID'];
        $this->payments[$id] = [['cf_payment_id' => $ref, 'payment_status' => 'SUCCESS', 'payment_group' => 'upi']];
    }

    private function webhook(string $orderId): TestResponse
    {
        $body = json_encode(['type' => 'PAYMENT_SUCCESS_WEBHOOK', 'data' => ['order' => ['order_id' => $orderId]]]);

        return $this->call('POST', '/webhooks/cashfree', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_WEBHOOK_TIMESTAMP' => '1797227000',
            'HTTP_X_WEBHOOK_SIGNATURE' => base64_encode(hash_hmac('sha256', '1797227000'.$body, 'zz-secret-789', true)),
        ], $body);
    }
}
