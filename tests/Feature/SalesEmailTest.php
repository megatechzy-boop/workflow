<?php

namespace Tests\Feature;

use App\Enums\Permission;
use App\Enums\Role;
use App\Mail\SalesMessage;
use App\Models\Lead;
use App\Models\SalesEmail;
use App\Models\User;
use App\Notifications\WorkflowNotification;
use App\Support\SalesEmails;
use App\Support\SalesMailbox;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Sales > Email: the shared sales@ mailbox (no real IMAP / SMTP: the mailbox is a fake, mail is faked) */
class SalesEmailTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $sam;

    private User $tara;

    private User $noMail;

    /** What the fake Inbox holds */
    private array $inbox = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.sales_mail.username' => 'sales@megatechzy.com', 'services.sales_mail.password' => 'secret']);
        Storage::fake('local');
        Notification::fake();
        Mail::fake();
        $this->admin = User::factory()->create(['role' => Role::Admin]);
        $this->sam = User::factory()->create(['role' => Role::SalesExecutive, 'name' => 'Sam Sales']);
        $this->tara = User::factory()->create(['role' => Role::SalesExecutive, 'name' => 'Tara']);
        $this->noMail = User::factory()->create(['role' => Role::SalesExecutive]);
        foreach ([$this->sam, $this->tara] as $u) {
            DB::table('user_permissions')->insert(['user_id' => $u->id, 'permission' => Permission::SalesEmail->value]);
        }
        $test = $this;
        $this->app->instance(SalesMailbox::class, new class($test) extends SalesMailbox
        {
            public array $appended = [];

            public function __construct(private $test) {}

            public function fetchAfter(int $uid): array
            {
                return array_values(array_filter($this->test->inbox(), fn ($m) => $m['uid'] > $uid));
            }

            public function appendSent(string $raw): void
            {
                $this->appended[] = $raw;
            }
        });
    }

    public function inbox(): array
    {
        return $this->inbox;
    }

    private function mail(int $uid, string $from, string $subject, array $attachments = []): array
    {
        return ['uid' => $uid, 'message_id' => "m$uid@client.com", 'from_email' => $from, 'from_name' => ucfirst(strtok($from, '@')),
            'to' => ['sales@megatechzy.com'], 'cc' => [], 'subject' => $subject, 'body' => "Hello\nPlease send the rates.",
            'date' => Carbon::parse('2026-12-16 11:00'), 'attachments' => $attachments];
    }

    public function test_new_mails_are_saved_matched_to_the_lead_and_the_right_people_are_told(): void
    {
        $lead = Lead::create(['name' => 'Asha', 'phone' => '9822233344', 'email' => 'Asha@Yoga.com', 'channel' => 'manual', 'assigned_to' => $this->sam->id]);
        $this->inbox = [
            $this->mail(5, 'asha@yoga.com', 'Rates?', [['name' => 'Brief.PDF', 'content' => '%PDF', 'size' => 4], ['name' => 'big.mov', 'content' => null, 'size' => 20_000_000]]),
            $this->mail(6, 'someone@else.com', 'Hi'),
        ];

        $this->assertSame(2, SalesEmails::sync());
        $this->assertSame(0, SalesEmails::sync()); // already saved

        $fromLead = SalesEmail::where('uid', 5)->first();
        $this->assertSame($lead->id, $fromLead->lead_id);
        $this->assertSame(['brief.pdf', 'big.mov'], array_column($fromLead->attachments, 'name'));
        Storage::disk('local')->assertExists($fromLead->attachments[0]['path']);
        $this->assertNull($fromLead->attachments[1]['path']); // too big: stays in webmail
        $this->assertSame('Email received: Rates?', $lead->activities()->latest('id')->value('body'));

        $about = fn (string $who) => fn ($n) => str_contains($n->title, $who);
        Notification::assertSentTo([$this->admin, $this->sam], WorkflowNotification::class, $about('Asha (lead)'));
        Notification::assertNotSentTo($this->tara, WorkflowNotification::class, $about('Asha (lead)')); // the lead is Sam's
        Notification::assertSentTo([$this->admin, $this->sam, $this->tara], WorkflowNotification::class, $about('Someone'));
        Notification::assertNotSentTo($this->noMail, WorkflowNotification::class);
    }

    public function test_team_reads_and_replies_and_the_reply_is_threaded_and_signed(): void
    {
        $this->inbox = [$this->mail(1, 'asha@yoga.com', 'Rates?')];
        SalesEmails::sync();

        $this->actingAs($this->tara)->get(route('crm.email.index'))->assertOk()->assertSee('Asha')->assertSee('1 new')->assertSee('Rates?');
        $this->get(route('crm.email.show', ['address' => 'asha@yoga.com']))->assertOk()->assertSee('Please send the rates.')->assertSee('Re: Rates?');
        $this->assertNotNull(SalesEmail::first()->read_at); // shared: read for everyone

        $this->post(route('crm.email.send'), ['to' => 'asha@yoga.com', 'subject' => 'Re: Rates?', 'body' => 'Here they are.',
            'reply_to' => SalesEmail::first()->id, 'files' => [UploadedFile::fake()->create('Rate Card.pdf', 50, 'application/pdf')]])
            ->assertRedirect(route('crm.email.show', ['address' => 'asha@yoga.com']));

        Mail::assertSent(SalesMessage::class, fn (SalesMessage $m) => $m->toEmail === 'asha@yoga.com' && $m->inReplyTo === 'm1@client.com'
            && str_contains($m->text, "Here they are.\n\n-- \nTara") && $m->files[0]['name'] === 'rate-card.pdf');
        $out = SalesEmail::where('direction', 'out')->first();
        $this->assertSame($this->tara->id, $out->user_id);
        $this->get(route('crm.email.show', ['address' => 'asha@yoga.com']))->assertSee('Sent by Tara');
    }

    public function test_new_email_from_the_lead_page_and_who_may_open_it(): void
    {
        $lead = Lead::create(['name' => 'Ravi', 'phone' => '9822233355', 'email' => 'ravi@shop.in', 'channel' => 'manual', 'assigned_to' => $this->sam->id]);
        $this->actingAs($this->sam)->get(route('crm.leads.show', $lead))->assertSee(route('crm.email.create', ['lead' => $lead->id]), false);
        $this->get(route('crm.email.create', ['lead' => $lead->id]))->assertOk()->assertSee('ravi@shop.in');
        $this->post(route('crm.email.send'), ['to' => 'ravi@shop.in', 'subject' => 'Our packages', 'body' => 'Hi Ravi'])->assertSessionHasNoErrors();
        $this->assertSame($lead->id, SalesEmail::sole()->lead_id);
        $this->assertSame('Email sent: Our packages', $lead->activities()->latest('id')->value('body'));
        $this->get(route('crm.leads.show', $lead))->assertSee('Email (1)');

        $this->actingAs($this->noMail)->get(route('crm.email.index'))->assertForbidden();
        $this->actingAs($this->noMail)->get(route('crm.leads.index'))->assertDontSee(route('crm.email.index'), false);
        $this->actingAs($this->admin)->get(route('crm.email.index'))->assertOk();

        config(['services.sales_mail.password' => null]); // not connected: nothing sent, the page says why
        $this->actingAs($this->sam)->get(route('crm.email.index'))->assertSee('not connected yet');
        $this->post(route('crm.email.send'), ['to' => 'ravi@shop.in', 'subject' => 'x', 'body' => 'y'])->assertSessionHasErrors('body');
    }

    public function test_the_real_mail_is_built_from_sales_with_thread_headers_and_copied_to_sent(): void
    {
        Mail::swap(new \Illuminate\Mail\MailManager($this->app)); // the real mailer, with an in-memory transport
        config(['mail.mailers.sales.transport' => 'array']);
        $this->inbox = [$this->mail(1, 'asha@yoga.com', 'Rates?')];
        SalesEmails::sync();

        SalesEmails::send($this->tara, 'asha@yoga.com', 'Re: Rates?', 'Here they are.', [UploadedFile::fake()->create('rates.pdf', 5, 'application/pdf')], SalesEmail::first());

        $raw = app(SalesMailbox::class)->appended[0];
        $this->assertStringContainsString('From: Mega Techzy Sales <sales@megatechzy.com>', $raw);
        $this->assertStringContainsString('In-Reply-To: <m1@client.com>', $raw);
        $this->assertStringContainsString('Message-Id: <'.SalesEmail::where('direction', 'out')->value('message_id').'>', $raw);
        $this->assertStringContainsString('filename=rates.pdf', $raw);
        $this->assertStringContainsString("Here they are.\r\n\r\n--=20\r\nTara", $raw);
    }

    public function test_html_only_mail_becomes_plain_text(): void
    {
        $this->assertSame("Hi Asha\nRates below\n\nThanks", SalesMailbox::htmlToText('<style>p{}</style><p>Hi Asha<br>Rates&nbsp;below</p><p></p><div>Thanks</div>'));
    }
}
