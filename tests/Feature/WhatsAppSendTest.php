<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\User;
use App\Models\WhatsAppChat;
use App\Models\WhatsAppMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Templates made from Settings > WhatsApp, lead welcome, follow-up reminder, invoice / receipt PDF, lead's WhatsApp button */
class WhatsAppSendTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    /** Templates Meta has (all approved unless the test says otherwise) */
    private array $templates = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.meta.app_id' => 'APP1', 'services.meta.app_secret' => 'app-secret', 'services.whatsapp' => [
            'token' => 'wa-token', 'waba_id' => 'WABA1', 'phone_id' => 'PHONE1', 'verify_token' => 'verify-me',
        ]]);
        $this->admin = User::factory()->create(['role' => Role::Admin]);
        $this->templates = [
            ['name' => 'lead_welcome', 'language' => 'en', 'category' => 'UTILITY', 'status' => 'APPROVED',
                'components' => [['type' => 'BODY', 'text' => 'Hi {{1}}, thank you for your enquiry about {{2}}.']]],
            ['name' => 'follow_up_reminder', 'language' => 'en', 'category' => 'UTILITY', 'status' => 'APPROVED',
                'components' => [['type' => 'BODY', 'text' => 'Hi {{1}}, a reminder of your {{2}} on {{3}} about {{4}}.']]],
            ['name' => 'bill_document', 'language' => 'en', 'category' => 'UTILITY', 'status' => 'APPROVED',
                'components' => [['type' => 'HEADER', 'format' => 'DOCUMENT'], ['type' => 'BODY', 'text' => 'Hi {{1}}, your {{2}} no. {{3}} for {{4}}.']]],
        ];
        Http::fake(function (Request $request) {
            $url = $request->url();

            return match (true) {
                str_contains($url, '/message_templates') && $request->method() === 'GET' => Http::response(['data' => $this->templates]),
                str_contains($url, '/message_templates') => Http::response(['id' => 'T1', 'status' => 'PENDING']),
                str_contains($url, '/APP1/uploads') => Http::response(['id' => 'upload:S1']),
                str_contains($url, '/upload:S1') => Http::response(['h' => 'sample-handle']),
                str_contains($url, '/PHONE1/media') => Http::response(['id' => 'MEDIA1']),
                str_contains($url, '/PHONE1/messages') => Http::response(['messages' => [['id' => 'wamid.out'.uniqid()]]]),
                default => Http::response([]),
            };
        });
    }

    private function sent(): \Illuminate\Support\Collection
    {
        return collect(Http::recorded())->map(fn ($pair) => $pair[0])->filter(fn (Request $r) => str_contains($r->url(), '/PHONE1/messages'))->values();
    }

    public function test_admin_sends_the_ready_templates_to_meta_from_settings(): void
    {
        $this->templates = [];
        $this->actingAs($this->admin)->get(route('admin.whatsapp.settings'))->assertOk()->assertSee('ready templates');
        $this->post(route('admin.whatsapp.templates.ready'))->assertSessionHas('status');

        $made = collect(Http::recorded())->map(fn ($pair) => $pair[0])
            ->filter(fn (Request $r) => $r->method() === 'POST' && str_contains($r->url(), '/WABA1/message_templates'))->values();
        $this->assertSame(['lead_welcome', 'follow_up_reminder', 'bill_document', 'payment_reminder',
            'missed_call', 'package_details', 'sales_proposal', 'meeting_confirmed', 'enquiry_follow_up', 'bill_with_payment',
            'bill_ready', 'payment_received', 'post_published', 'files_expiring', 'client_onboarding', 'report_ready', 'approval_pending', 'video_needed', 'reshoot_needed'], $made->map(fn ($r) => $r['name'])->all());
        // the sales PDFs carry a document header; each body has a sample per blank
        $this->assertSame('DOCUMENT', $made[6]['components'][0]['format']);
        $made->each(fn ($r) => $this->assertSame(substr_count(collect($r['components'])->firstWhere('type', 'BODY')['text'], '{{'),
            count(collect($r['components'])->firstWhere('type', 'BODY')['example']['body_text'][0])));
        $this->assertSame(['UTILITY'], $made->pluck('category')->unique()->values()->all());
        $this->assertSame('sample-handle', $made[2]['components'][0]['example']['header_handle'][0]);
        $sample = collect(Http::recorded())->first(fn ($pair) => str_contains($pair[0]->url(), '/upload:S1'))[0];
        $this->assertStringStartsWith('%PDF-1.4', $sample->body());

        // own template: every blank needs a sample value
        $this->post(route('admin.whatsapp.templates.store'), ['name' => 'payment_due', 'category' => 'UTILITY',
            'body' => 'Hi {{1}}, your payment of {{2}} is due.', 'examples' => 'Asha'])->assertSessionHasErrors('examples');
        $this->post(route('admin.whatsapp.templates.store'), ['name' => 'Payment Due', 'category' => 'UTILITY',
            'body' => 'Hi there.'])->assertSessionHasErrors('name');
        $this->post(route('admin.whatsapp.templates.store'), ['name' => 'payment_due', 'category' => 'UTILITY',
            'body' => 'Hi {{1}}, your payment of {{2}} is due.', 'examples' => "Asha\nRs. 500"])->assertSessionHas('status');
        Http::assertSent(fn (Request $r) => ($r['name'] ?? null) === 'payment_due' && $r['components'][0]['example']['body_text'] === [['Asha', 'Rs. 500']]);
    }

    public function test_settings_page_shows_what_needs_attention(): void
    {
        $this->templates[0]['status'] = 'REJECTED';
        $this->templates[0]['rejected_reason'] = 'INVALID_FORMAT';
        $this->templates[1]['status'] = 'PENDING';
        $this->actingAs($this->admin)->get(route('admin.whatsapp.settings'))->assertOk()
            ->assertSeeInOrder(['Templates approved', '1 of 3', '1 in review, 1 not usable', 'Needs attention', 'Welcome to a new lead', 'Rejected: invalid format',
                'ready templates not sent to Meta yet', 'Payment reminder', "Add the app's ready templates"])
            ->assertSee('Reason: invalid format');

        // everything made and approved: no attention box, no button
        $this->templates = collect(\App\Support\WhatsAppTemplates::ready())->map(fn ($t, $name) => ['name' => $name, 'language' => 'en', 'category' => 'UTILITY',
            'status' => 'APPROVED', 'components' => [['type' => 'BODY', 'text' => $t['body']]]])->values()->all();
        $this->get(route('admin.whatsapp.settings'))->assertOk()->assertDontSee('Needs attention')->assertDontSee("Add the app's ready templates")
            ->assertSee('Invoice PDF with ways to pay');
    }

    public function test_website_enquiry_gets_the_welcome_once(): void
    {
        $form = ['name' => 'Asha Patil', 'phone' => '98765 43210', 'needs' => ['SEO'], 'goal' => 'More leads', 'consent' => '1'];
        $this->post(route('enquiry.submit'), $form)->assertRedirect(route('enquiry.thanks'));

        $lead = Lead::where('name', 'Asha Patil')->sole();
        $this->assertCount(1, $this->sent());
        $this->assertSame(['type' => 'text', 'text' => 'Asha'], $this->sent()[0]['template']['components'][0]['parameters'][0]);
        $this->assertSame('SEO', $this->sent()[0]['template']['components'][0]['parameters'][1]['text']);
        $this->assertSame('919876543210', $this->sent()[0]['to']);
        $this->assertSame($lead->whatsapp_chat_id, WhatsAppChat::sole()->id);
        $this->assertTrue($lead->activities()->where('body', 'WhatsApp welcome sent')->exists());

        \App\Support\LeadIntake::capture(['name' => 'Asha again', 'phone' => '9876543210'], 'website'); // same number: a duplicate
        app()->terminate();
        $this->assertSame(2, Lead::count());
        $this->assertCount(1, $this->sent()); // no second welcome
    }

    public function test_no_welcome_while_the_template_is_not_approved(): void
    {
        $this->templates[0]['status'] = 'PENDING';
        $this->templates = array_values(array_filter($this->templates, fn ($t) => $t['status'] === 'APPROVED'));
        $this->post(route('enquiry.submit'), ['name' => 'Asha', 'phone' => '9876543210', 'needs' => ['SEO'], 'goal' => 'More leads', 'consent' => '1']);

        $this->assertCount(0, $this->sent());
        $this->assertSame(1, Lead::count());
    }

    public function test_lead_whatsapp_button_opens_the_inbox_chat_for_people_with_the_inbox(): void
    {
        $lead = Lead::create(['name' => 'Asha', 'phone' => '09876543210', 'channel' => 'excel']);
        $this->actingAs($this->admin)->get(route('crm.leads.show', $lead))->assertSee(route('whatsapp.lead', $lead), false);
        $chat = null;
        $this->get(route('whatsapp.lead', $lead))->assertRedirect(route('whatsapp.show', $chat = WhatsAppChat::where('wa_id', '919876543210')->first()));
        $this->assertSame($chat->id, $lead->fresh()->whatsapp_chat_id);

        $sales = User::factory()->create(['role' => Role::SalesExecutive]);
        $lead->update(['assigned_to' => $sales->id]);
        $this->actingAs($sales)->get(route('crm.leads.show', $lead))->assertOk()->assertSee('https://wa.me/919876543210', false);
        $this->get(route('whatsapp.lead', $lead))->assertForbidden();
    }

    public function test_follow_up_reminder_only_for_one_still_ahead(): void
    {
        $lead = Lead::create(['name' => 'Asha Patil', 'phone' => '9876543210', 'channel' => 'excel', 'needs' => ['Local SEO']]);
        $ahead = $lead->followUps()->create(['due_at' => now()->addDay()->setTime(11, 0), 'type' => 'call']);
        $missed = $lead->followUps()->create(['due_at' => now()->subDay(), 'type' => 'call']);

        $this->actingAs($this->admin)->get(route('crm.leads.show', $lead))->assertSee(route('crm.follow-ups.whatsapp', $ahead), false)
            ->assertDontSee(route('crm.follow-ups.whatsapp', $missed), false);
        $this->post(route('crm.follow-ups.whatsapp', $ahead))->assertSessionHas('status');
        $params = collect($this->sent()[0]['template']['components'][0]['parameters'])->pluck('text')->all();
        $this->assertSame(['Asha', 'call', $ahead->due_at->format('d M, h:i a'), 'Local SEO'], $params);
        $this->assertSame('follow_up_reminder', $this->sent()[0]['template']['name']);

        $this->post(route('crm.follow-ups.whatsapp', $missed))->assertSessionHasErrors('whatsapp');
        $this->assertCount(1, $this->sent());
    }

    public function test_bill_message_has_upi_and_link_once_approved_and_live(): void
    {
        config(['business.bank.upi' => 'biz@upi', 'services.cashfree' => ['app_id' => 'TEST1', 'secret' => 's'], 'services.razorpay.key_id' => null]);
        $client = Client::create(['name' => 'Sunrise Yoga', 'phone' => '9822233344']);
        $bill = Invoice::create(['client_id' => $client->id, 'invoice_date' => '2026-12-01', 'due_date' => '2026-12-05', 'sent_at' => now(),
            'items' => [['name' => 'Growth package', 'qty' => 1, 'rate' => 15000, 'kind' => 'package']]]);
        $send = function () use ($bill) {
            $this->actingAs($this->admin)->postJson(route('admin.billing.whatsapp', $bill), ['file' => UploadedFile::fake()->create('invoice.pdf', 40, 'application/pdf')])->assertOk();

            return $this->sent()->last()['template'];
        };
        config(['services.cashfree.app_id' => 'LIVE1']);
        $this->assertSame('bill_document', $send()['name']); // still in review at Meta

        $this->templates[] = ['name' => 'bill_with_payment', 'language' => 'en', 'category' => 'UTILITY', 'status' => 'APPROVED',
            'components' => [['type' => 'HEADER', 'format' => 'DOCUMENT'], ['type' => 'BODY', 'text' => \App\Support\WhatsAppTemplates::ready()['bill_with_payment']['body']]]];
        \Illuminate\Support\Facades\Cache::flush();
        $bill->payments()->create(['date' => '2026-12-04', 'method' => 'UPI', 'amount' => 5000]);
        $template = $send();
        $this->assertSame('bill_with_payment', $template['name']);
        $params = collect($template['components'][1]['parameters'])->pluck('text');
        $this->assertSame(['Sunrise Yoga', $bill->number, 'Rs. 10,000', '05 Dec 2026', 'biz@upi'], $params->take(5)->all());
        $this->get($params[5])->assertOk()->assertSee('FREE · no charge')->assertSee('biz@upi')->assertSee('Card / netbanking')->assertSee('Pay ₹10,000');

        config(['services.cashfree.app_id' => 'TEST1']); // test keys: no link for clients
        $this->assertSame('bill_document', $send()['name']);
        config(['services.cashfree.app_id' => 'LIVE1']);
        $bill->payments()->create(['date' => '2026-12-05', 'method' => 'UPI', 'amount' => 10000]); // paid: nothing to ask for
        $this->assertSame('bill_document', $send()['name']);
    }

    public function test_unpaid_bills_are_reminded_on_whatsapp_once_the_template_is_approved(): void
    {
        $this->travelTo('2026-12-08 10:00:00');
        $bill = fn (string $name, ?string $phone, string $due, ?string $sent = '2026-12-01') => Invoice::create([
            'client_id' => Client::create(['name' => $name, 'phone' => $phone])->id, 'invoice_date' => '2026-12-01', 'due_date' => $due, 'sent_at' => $sent,
            'items' => [['name' => 'Growth package', 'qty' => 1, 'rate' => 15000, 'kind' => 'package']]]);
        $late = $bill('Sunrise Yoga', '98222 33344', '2026-12-05');
        $late->payments()->create(['date' => '2026-12-06', 'method' => 'UPI', 'amount' => 5000]); // only the rest is asked for
        $ahead = $bill('Acme', '98222 33355', '2026-12-10');
        $bill('No Phone', null, '2026-12-08');
        $bill('Not Sent', '98222 33366', '2026-12-08', null);
        $bill('Another Day', '98222 33377', '2026-12-09');

        \App\Support\Billing::remind();
        $this->assertCount(0, $this->sent()); // template still in review: only bell, push and email

        $this->templates[] = ['name' => 'payment_reminder', 'language' => 'en', 'category' => 'UTILITY', 'status' => 'APPROVED',
            'components' => [['type' => 'BODY', 'text' => 'Hi {{1}}, invoice {{2}} for {{3}} is due on {{4}}.']]];
        \Illuminate\Support\Facades\Cache::flush();
        \Illuminate\Support\Facades\Notification::fake();
        $this->assertSame(3, \App\Support\Billing::remind());
        $this->assertSame([
            ['919822233344', 'Sunrise Yoga', $late->number, 'Rs. 10,000', '05 Dec 2026 (3 days overdue)'],
            ['919822233355', 'Acme', $ahead->number, 'Rs. 15,000', '10 Dec 2026'],
        ], $this->sent()->map(fn ($r) => [$r['to'], ...collect($r['template']['components'][0]['parameters'])->pluck('text')])->all());
        \Illuminate\Support\Facades\Notification::assertSentTo($this->admin, \App\Notifications\WorkflowNotification::class,
            fn ($n) => str_contains($n->message, 'WhatsApp: 2 sent, not sent: No Phone (no phone number).'));

        \App\Support\Billing::remind(); // run again the same day: not sent twice
        $this->assertCount(2, $this->sent());
    }

    public function test_invoice_pdf_goes_as_a_file_inside_24_hours_else_with_the_template(): void
    {
        $client = Client::create(['name' => 'Sunrise Yoga', 'phone' => '+91 98222-33344']);
        $bill = Invoice::create(['client_id' => $client->id, 'invoice_date' => '2026-12-01', 'due_date' => '2026-12-05', 'sent_at' => now(),
            'items' => [['name' => 'Growth package', 'qty' => 1, 'rate' => 15000, 'kind' => 'package']]]);
        $pdf = fn () => UploadedFile::fake()->create('invoice.pdf', 40, 'application/pdf');

        $this->actingAs($this->admin)->get(route('admin.billing.show', $bill))->assertSee('Send on WhatsApp');
        $this->postJson(route('admin.billing.whatsapp', $bill), ['file' => $pdf()])->assertOk()->assertJson(['message' => 'Invoice sent on WhatsApp to Sunrise Yoga.']);
        $first = $this->sent()[0];
        $this->assertSame('bill_document', $first['template']['name']);
        $this->assertSame('MEDIA1', $first['template']['components'][0]['parameters'][0]['document']['id']);
        $this->assertSame(['Sunrise Yoga', 'invoice', $bill->number, 'Rs. 15,000.00'], collect($first['template']['components'][1]['parameters'])->pluck('text')->all());

        WhatsAppChat::sole()->update(['last_inbound_at' => now()->subHour()]); // the client wrote: free PDF inside 24 hours
        $payment = $bill->payments()->create(['date' => '2026-12-04', 'method' => 'UPI', 'amount' => 5000]);
        $this->postJson(route('admin.billing.receipt.whatsapp', $payment), ['file' => $pdf()])->assertOk();
        $this->assertSame('document', $this->sent()[1]['type']);
        $this->assertSame('Payment receipt '.$payment->number.' · Rs. 5,000.00', $this->sent()[1]['document']['caption']);
        $this->assertSame(2, WhatsAppMessage::where('direction', 'out')->count());

        // Inside 24 hours an unpaid bill says how to pay: our UPI (free), and the link once online payment is live
        config(['business.bank.upi' => 'biz@upi']);
        $this->postJson(route('admin.billing.whatsapp', $bill), ['file' => $pdf()])->assertOk();
        $caption = $this->sent()[2]['document']['caption'];
        $this->assertStringContainsString('To pay: Rs. 10,000, due on 05 Dec 2026', $caption);
        $this->assertStringContainsString('*FREE:* pay by UPI to biz@upi', $caption);
        $this->assertStringNotContainsString('netbanking', $caption);

        $client->update(['phone' => null]);
        $this->postJson(route('admin.billing.whatsapp', $bill), ['file' => $pdf()])->assertStatus(422)->assertJson(['message' => 'This client has no phone number (Clients > Edit).']);
    }
}
