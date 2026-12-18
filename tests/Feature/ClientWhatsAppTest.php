<?php

namespace Tests\Feature;

use App\Enums\CalendarStatus;
use App\Enums\ContentStatus;
use App\Enums\Role;
use App\Models\Calendar;
use App\Models\Client;
use App\Models\ClientMessage;
use App\Models\Content;
use App\Models\Invoice;
use App\Models\MetaPage;
use App\Models\MetaPost;
use App\Models\Task;
use App\Models\User;
use App\Support\Billing;
use App\Support\ClientWhatsApp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/** WhatsApp the app sends to clients by itself: bill, payment, published, files, onboarding, report, approval, Reel video */
class ClientWhatsAppTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private User $smm;

    /** Template names Meta has approved */
    private array $approved = [];

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        config(['services.meta.graph' => 'https://graph.facebook.com/v21.0', 'services.whatsapp' => [
            'token' => 'wa-token', 'waba_id' => 'WABA1', 'phone_id' => 'PHONE1', 'verify_token' => 'v',
        ]]);
        $this->approved = array_values(ClientWhatsApp::TEMPLATES);
        Http::fake(function (Request $request) {
            $url = $request->url();

            return match (true) {
                str_contains($url, '/message_templates') => Http::response(['data' => collect(ClientWhatsApp::readyTemplates())
                    ->filter(fn ($t, $name) => in_array($name, $this->approved, true))
                    ->map(fn ($t, $name) => ['name' => $name, 'language' => 'en', 'category' => 'UTILITY', 'components' => [['type' => 'BODY', 'text' => $t['body']]]])
                    ->values()->all()]),
                str_contains($url, '/PHONE1/messages') => Http::response(['messages' => [['id' => 'wamid.'.uniqid()]]]),
                str_contains($url, '/IG1') => Http::response(['permalink' => 'https://www.instagram.com/p/ABC/']),
                default => Http::response([]),
            };
        });
        $this->travelTo('2026-12-16 11:00:00'); // a Wednesday
        $this->client = Client::create(['name' => 'Sunrise Yoga', 'phone' => '98222 33344']);
        $this->smm = User::factory()->create(['role' => Role::SocialMediaManager]);
    }

    /** [template name, blanks] of each WhatsApp sent */
    private function sent(): array
    {
        return collect(Http::recorded())->map(fn ($pair) => $pair[0])->filter(fn (Request $r) => str_contains($r->url(), '/PHONE1/messages'))
            ->map(fn (Request $r) => [$r['template']['name'], collect($r['template']['components'][0]['parameters'])->pluck('text')->all()])->values()->all();
    }

    private function runOnce(): int
    {
        Cache::forget('whatsapp-templates');

        return ClientWhatsApp::run();
    }

    private function bill(): Invoice
    {
        return Invoice::create(['client_id' => $this->client->id, 'invoice_date' => '2026-12-01', 'due_date' => '2026-12-20',
            'items' => [['name' => 'Growth package', 'qty' => 1, 'rate' => 15000, 'kind' => 'package']]]);
    }

    private function content(ContentStatus $status, string $type = 'post'): Content
    {
        $calendar = Calendar::whereDate('month', '2026-12-01')->first()
            ?? Calendar::create(['client_id' => $this->client->id, 'month' => '2026-12-01', 'status' => CalendarStatus::ClientApproved, 'created_by' => $this->smm->id]);
        $item = $calendar->items()->create(['post_date' => '2026-12-12', 'post_types' => ['instagram_'.$type], 'client_status' => 'approved']);
        $task = Task::forceCreate(['calendar_item_id' => $item->id, 'assigned_to' => $this->smm->id, 'assigned_by' => $this->smm->id, 'deadline' => '2026-12-10']);

        return Content::forceCreate(['task_id' => $task->id, 'post_type' => $type, 'approver_id' => $this->smm->id, 'status' => $status, 'current_version' => 1]);
    }

    public function test_new_client_gets_the_onboarding_form_link(): void
    {
        Client::create(['name' => 'Mega Techzy', 'phone' => '98222 00000', 'is_internal' => true]); // internal: nothing
        $this->assertSame(1, $this->runOnce());
        $token = $this->client->fresh()->onboarding_token;
        $this->assertNotNull($token);
        $this->assertSame([['client_onboarding', ['Sunrise Yoga', route('onboarding.form', $token)]]], $this->sent());
        $this->assertSame(0, $this->runOnce()); // once
    }

    public function test_sent_bill_and_payment_go_with_signed_links_that_open_without_login(): void
    {
        ClientMessage::query()->update(['status' => 'sent']); // onboarding
        $bill = $this->bill();
        Billing::send($bill);
        $payment = $bill->payments()->create(['date' => '2026-12-16', 'method' => 'UPI', 'amount' => 5000]);
        $this->assertSame(2, $this->runOnce());

        [$billMsg, $payMsg] = $this->sent();
        $this->assertSame(['bill_ready', ['Sunrise Yoga', $bill->number, 'Rs. 10,000', '20 Dec 2026']], [$billMsg[0], array_slice($billMsg[1], 0, 4)]);
        $this->assertSame(['payment_received', ['Sunrise Yoga', 'Rs. 5,000', $bill->number, $payment->number]], [$payMsg[0], array_slice($payMsg[1], 0, 4)]);

        $this->get($billMsg[1][4])->assertOk()->assertSee($bill->number)->assertSee('Download PDF')->assertDontSee('>Back<', false);
        $this->get($payMsg[1][4])->assertOk()->assertSee($payment->number);
        $this->get(route('bill.public', $bill))->assertForbidden(); // not signed
    }

    public function test_quiet_hours_unapproved_templates_and_internal_brands(): void
    {
        ClientMessage::query()->update(['status' => 'sent']);
        $this->travelTo('2026-12-16 22:30:00');
        Billing::send($this->bill());
        $this->assertSame(0, $this->runOnce()); // waits for the morning
        $this->assertSame('waiting', ClientMessage::where('kind', 'bill')->value('status'));

        $this->travelTo('2026-12-17 09:05:00');
        $this->approved = [];
        $this->assertSame(0, $this->runOnce());
        $this->assertSame('skipped', ClientMessage::where('kind', 'bill')->value('status')); // not kept for later
        $this->assertSame([], $this->sent());
    }

    public function test_published_post_sends_the_instagram_link(): void
    {
        ClientMessage::query()->update(['status' => 'sent']);
        $content = $this->content(ContentStatus::Scheduled, 'reel');
        $page = MetaPage::create(['page_id' => 'P1', 'name' => 'Sunrise', 'access_token' => 'page-token']);
        MetaPost::create(['content_id' => $content->id, 'meta_page_id' => $page->id, 'platform' => 'instagram', 'status' => 'done', 'post_id' => 'IG1']);
        $content->update(['status' => ContentStatus::Published]);
        $content->update(['current_version' => 2]); // saved again: no second message

        $this->assertSame(1, $this->runOnce());
        $this->assertSame([['post_published', ['Sunrise Yoga', 'reel', '12 Dec', 'https://www.instagram.com/p/ABC/']]], $this->sent());
    }

    public function test_approval_and_video_reminders_every_3_days_and_the_report_on_the_5th(): void
    {
        ClientMessage::query()->update(['status' => 'sent']);
        User::factory()->create(['role' => Role::Client, 'client_id' => $this->client->id]);
        Calendar::create(['client_id' => $this->client->id, 'month' => '2027-01-01', 'status' => CalendarStatus::ApproverApproved, 'created_by' => $this->smm->id]);
        $this->content(ContentStatus::ClientReview);
        $this->content(ContentStatus::ClientReview);
        Calendar::whereDate('month', '2026-12-01')->first()->items()->create(['post_date' => '2026-12-22', 'post_types' => ['instagram_reel'], 'client_status' => 'later']);

        $this->travelTo('2026-12-16 09:30:00');
        $this->assertSame(0, $this->runOnce()); // daily ones from 10 am
        $this->travelTo('2026-12-16 10:01:00');
        $this->assertSame(2, $this->runOnce());
        $this->assertSame([
            ['approval_pending', ['Sunrise Yoga', 'the January calendar and 2 posts are', route('dashboard')]],
            ['video_needed', ['Sunrise Yoga', 'the reel of 22 Dec', route('calendars.show', Calendar::whereDate('month', '2026-12-01')->first())]],
        ], $this->sent());
        $this->assertSame(0, $this->runOnce()); // once a day

        // Each one only every 3 days
        foreach (['2026-12-17', '2026-12-18'] as $day) {
            $this->travelTo("$day 10:01:00");
            $this->runOnce();
            $this->assertSame(0, ClientMessage::whereDate('created_at', $day)->count());
        }
        $this->travelTo('2026-12-19 10:01:00');
        $this->runOnce();
        $this->assertSame(['approval', 'video'], ClientMessage::whereDate('created_at', '2026-12-19')->pluck('kind')->all());

        $this->travelTo('2027-01-05 10:00:00');
        Content::query()->update(['status' => ContentStatus::Approved]);
        Calendar::query()->update(['status' => CalendarStatus::ClientApproved]);
        $this->runOnce();
        $this->assertContains(['report_ready', ['Sunrise Yoga', 'December 2026', route('reports.monthly', ['client' => $this->client->id, 'month' => '2026-12'])]], $this->sent());
    }

    public function test_files_notice_also_goes_on_whatsapp(): void
    {
        ClientMessage::query()->update(['status' => 'sent']);
        ClientWhatsApp::filesExpiring($this->client, 6, '20 Jan 2027');
        $this->runOnce();
        $this->assertSame([['files_expiring', ['Sunrise Yoga', '6 files', '20 Jan 2027', route('assets.index', ['client' => $this->client->id])]]], $this->sent());
    }

    public function test_ready_templates_list_has_the_client_ones(): void
    {
        $ready = \App\Support\WhatsAppTemplates::ready();
        foreach (ClientWhatsApp::TEMPLATES as $name) {
            $this->assertArrayHasKey($name, $ready);
            $this->assertSame(substr_count($ready[$name]['body'], '{{'), count($ready[$name]['examples']));
        }
        $this->assertTrue(URL::hasValidSignature(\Illuminate\Http\Request::create(URL::signedRoute('bill.public', 1))));
    }
}
