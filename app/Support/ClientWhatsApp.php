<?php

namespace App\Support;

use App\Enums\CalendarStatus;
use App\Enums\ContentStatus;
use App\Enums\Role;
use App\Models\Calendar;
use App\Models\CalendarItem;
use App\Models\Client;
use App\Models\ClientMessage;
use App\Models\Content;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Reshoot;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * WhatsApp messages the app sends to a client's phone by itself (Clients > Edit > phone), one template each:
 * new bill, payment received, post published (+ link), files to be deleted, onboarding form, monthly report (5th),
 * posts / calendar waiting for approval and Reel videos not sent yet (each at most every 3 days).
 * and a reshoot the editor asked for.
 * Events only add a row (never slow or break a page); whatsapp:clients sends them, never 22:00–09:00.
 * A template not approved yet = the message is skipped, not kept for later. Internal brands get nothing.
 */
class ClientWhatsApp
{
    public const TEMPLATES = [
        'bill' => 'bill_ready',
        'payment' => 'payment_received',
        'published' => 'post_published',
        'files' => 'files_expiring',
        'onboarding' => 'client_onboarding',
        'report' => 'report_ready',
        'approval' => 'approval_pending',
        'video' => 'video_needed',
        'reshoot' => 'reshoot_needed',
    ];

    /** Reminders (approval, video) and the report go out from this hour */
    public const DAILY_AT = 10;

    public const REPORT_DAY = 5;

    /** Approval and video reminders: each at most once in this many days per client */
    public const REMIND_EVERY_DAYS = 3;

    /** A message not sent by then (WhatsApp down, quiet hours) is dropped: old news */
    public const KEEP_HOURS = 48;

    /** @return array<string, array{label: string, category: string, header: ?string, body: string, examples: array<int, string>}> */
    public static function readyTemplates(): array
    {
        $biz = config('business.name');
        $t = fn (string $label, string $body, array $examples) => ['label' => $label, 'category' => 'UTILITY', 'header' => null, 'body' => $body, 'examples' => $examples];
        $link = 'https://workflow.megatechzy.com/…';

        return [
            self::TEMPLATES['bill'] => $t('New bill (client)',
                "Hi {{1}}, your bill {{2}} from {$biz} for {{3}} is ready, due on {{4}}. You can see it, pay by UPI or download the PDF here: {{5}} . Reply here if you have any question.",
                ['Sunrise Yoga', 'A00324', 'Rs. 15,000', '05 Jan 2027', $link]),
            self::TEMPLATES['payment'] => $t('Payment received (client)',
                "Hi {{1}}, thank you! We have received your payment of {{2}} for bill {{3}}. You can see and download receipt {{4}} here: {{5}} . Reply here if you have any question.",
                ['Sunrise Yoga', 'Rs. 15,000', 'A00324', 'A00039', $link]),
            self::TEMPLATES['published'] => $t('Post published (client)',
                "Hi {{1}}, your {{2}} of {{3}} is now live. You can see it here: {{4}} . Thank you for working with {$biz}.",
                ['Sunrise Yoga', 'reel', '12 Jan', 'https://www.instagram.com/p/…']),
            self::TEMPLATES['files'] => $t('Files to be deleted (client)',
                "Hi {{1}}, {{2}} you uploaded to the {$biz} app will be deleted from {{3}} (60 days after upload). Please download the ones you need here: {{4}} . Reply here if you want us to keep any.",
                ['Sunrise Yoga', '6 files', '20 Jan 2027', $link]),
            self::TEMPLATES['onboarding'] => $t('Onboarding form (client)',
                "Hi {{1}}, welcome to {$biz}! Please fill in your business details in this short form so we can start your work: {{2}} . Reply here if you have any question.",
                ['Sunrise Yoga', 'https://workflow.megatechzy.com/onboarding/…']),
            self::TEMPLATES['report'] => $t('Monthly report (client)',
                "Hi {{1}}, your social media report for {{2}} is ready. You can see it and download the PDF here: {{3}} . Reply here if you have any question.",
                ['Sunrise Yoga', 'December 2026', $link]),
            self::TEMPLATES['approval'] => $t('Waiting for approval (client)',
                "Hi {{1}}, {{2}} waiting for your approval in the {$biz} app. Please check them here: {{3}} . Reply here if you have any question.",
                ['Sunrise Yoga', 'the January calendar and 3 posts are', $link]),
            self::TEMPLATES['video'] => $t('Reel video needed (client)',
                "Hi {{1}}, we are waiting for your video for {{2}}. Please upload it in the {$biz} app here: {{3}} , or send it on this chat, so we can make it on time.",
                ['Sunrise Yoga', 'the reel of 12 Jan', $link]),
            self::TEMPLATES['reshoot'] => $t('Reshoot needed (client)',
                "Hi {{1}}, we need a new video for {{2}}. Reason: {{3}} . Please shoot it again and upload it in the {$biz} app here: {{4}} , or send it on this chat.",
                ['Sunrise Yoga', 'the reel of 12 Jan', 'Sound is not clear: no voice after 0:15', $link]),
        ];
    }

    // ---- Events: add the message (sent within a minute, or after 9 am) -----------------------------

    public static function billSent(Invoice $invoice): void
    {
        self::add($invoice->client, 'bill', 'bill-'.$invoice->id, ['invoice' => $invoice->id]);
    }

    public static function paymentSaved(Payment $payment): void
    {
        $invoice = $payment->invoice;
        if ($invoice?->sent_at) {
            self::add($invoice->client, 'payment', 'payment-'.$payment->id, ['payment' => $payment->id]);
        }
    }

    public static function published(Content $content): void
    {
        $client = $content->task?->item?->calendar?->client;
        if ($client) {
            self::add($client, 'published', 'published-'.$content->id, ['content' => $content->id]);
        }
    }

    public static function filesExpiring(Client $client, int $count, string $date): void
    {
        self::add($client, 'files', 'files-'.$client->id.'-'.today()->toDateString(), ['count' => $count, 'date' => $date]);
    }

    public static function newClient(Client $client): void
    {
        if (! $client->onboarded_at) {
            self::add($client, 'onboarding', 'onboarding-'.$client->id);
        }
    }

    /** The editor asked for a new video: with a normal message inside 24 h, else the template */
    public static function reshoot(Reshoot $reshoot): void
    {
        self::add($reshoot->item->calendar->client, 'reshoot', 'reshoot-'.$reshoot->id, ['reshoot' => $reshoot->id]);
    }

    private static function add(?Client $client, string $kind, string $key, array $data = []): void
    {
        if (! $client || $client->is_internal) {
            return;
        }
        ClientMessage::insertOrIgnore(['client_id' => $client->id, 'kind' => $kind, 'key' => $key, 'data' => json_encode($data),
            'status' => 'waiting', 'created_at' => now(), 'updated_at' => now()]);
    }

    // ---- whatsapp:clients (every minute) -----------------------------------------------------------

    /** Returns how many were sent */
    public static function run(): int
    {
        if (now()->hour < 9 || now()->hour >= 22) {
            return 0; // quiet hours: they wait for the morning
        }
        if (now()->hour >= self::DAILY_AT && Cache::add('client-whatsapp-daily-'.today()->toDateString(), true, now()->endOfDay())) {
            self::addDaily();
        }
        ClientMessage::where('status', 'waiting')->where('created_at', '<', now()->subHours(self::KEEP_HOURS))
            ->update(['status' => 'skipped', 'note' => 'Not sent within '.self::KEEP_HOURS.' hours.', 'updated_at' => now()]);

        $sent = 0;
        foreach (ClientMessage::with('client')->where('status', 'waiting')->orderBy('id')->limit(20)->get() as $message) {
            $sent += (int) self::send($message);
        }

        return $sent;
    }

    /** Once a day from 10 am: approval and video reminders (not on Sundays), the monthly report on the 5th */
    public static function addDaily(): void
    {
        $today = today()->toDateString();
        if (! today()->isSunday()) {
            Calendar::where('status', CalendarStatus::ApproverApproved)->pluck('client_id')
                ->merge(Content::where('status', ContentStatus::ClientReview)->with('task.item.calendar')->get()->map(fn ($c) => $c->task?->item?->calendar?->client_id))
                ->filter()->unique()->diff(self::remindedLately('approval'))
                ->each(fn ($id) => self::add(Client::find($id), 'approval', "approval-$id-$today"));

            self::videoRows()->pluck('calendar.client_id')->unique()->diff(self::remindedLately('video'))
                ->each(fn ($id) => self::add(Client::find($id), 'video', "video-$id-$today"));
        }
        if (today()->day === self::REPORT_DAY) {
            $month = today()->subMonthNoOverflow()->format('Y-m');
            Client::where('is_active', true)->where('is_internal', false)
                ->whereIn('id', User::where('role', Role::Client)->where('is_active', true)->whereNotNull('client_id')->pluck('client_id'))
                ->get()->each(fn (Client $c) => self::add($c, 'report', "report-{$c->id}-$month", ['month' => $month]));
        }
    }

    /** Clients who got this reminder in the last days (one that was skipped or failed does not count) */
    private static function remindedLately(string $kind)
    {
        return ClientMessage::where('kind', $kind)->whereIn('status', ['waiting', 'sent'])
            ->where('created_at', '>=', today()->subDays(self::REMIND_EVERY_DAYS - 1))->pluck('client_id');
    }

    /** "Video later" Reels of approved calendars that have no task yet (the client has not sent the video) */
    private static function videoRows()
    {
        return CalendarItem::with('calendar')->where('client_status', 'later')->whereDoesntHave('task')
            ->whereHas('calendar', fn ($q) => $q->where('status', CalendarStatus::ClientApproved))->orderBy('post_date')->get();
    }

    private static function send(ClientMessage $message): bool
    {
        $client = $message->client;
        try {
            $params = WhatsApp::ready() && $client->phone ? self::params($message) : null;
            $chat = $params !== null && $message->kind === 'reshoot' ? WhatsAppSend::chatFor($client->phone, $client->name) : null;
            if ($chat?->windowEndsAt()) {
                // The same words as the template, which Meta may not have approved yet
                $body = self::readyTemplates()[self::TEMPLATES['reshoot']]['body'];
                foreach ([$client->name, ...$params] as $i => $value) {
                    $body = str_replace('{{'.($i + 1).'}}', $value, $body);
                }
                WhatsApp::sendText($chat, $body, null);
                $message->update(['status' => 'sent', 'sent_at' => now()]);

                return true;
            }
            $template = $params === null ? null : WhatsAppTemplates::approved(self::TEMPLATES[$message->kind]);
            $skip = match (true) {
                ! WhatsApp::ready() => 'WhatsApp is not connected.',
                ! $client->phone => 'The client has no phone number.',
                $params === null => 'Nothing to tell any more.',
                ! $template => 'Template '.self::TEMPLATES[$message->kind].' is not approved yet.',
                default => null,
            };
            if ($skip) {
                $message->update(['status' => 'skipped', 'note' => $skip]);

                return false;
            }
            WhatsApp::sendTemplate(WhatsAppSend::chatFor($client->phone, $client->name), $template, [$client->name, ...$params], null, null);
            $message->update(['status' => 'sent', 'sent_at' => now()]);

            return true;
        } catch (Throwable $e) {
            $message->update(['status' => 'failed', 'note' => Str::limit($e->getMessage(), 250)]);

            return false;
        }
    }

    /** The template's blanks after the client's name, read now (null = no longer true, e.g. the posts were approved) */
    private static function params(ClientMessage $message): ?array
    {
        $data = $message->data ?? [];
        $client = $message->client;

        return match ($message->kind) {
            'bill' => ($invoice = Invoice::find($data['invoice'] ?? 0)) && $invoice->open() > 0
                ? [$invoice->number, self::rupees($invoice->open()), $invoice->due_date->format('d M Y'), URL::signedRoute('bill.public', $invoice)] : null,
            'payment' => ($payment = Payment::with('invoice')->find($data['payment'] ?? 0))
                ? [self::rupees($payment->amount), $payment->invoice->number, $payment->number, URL::signedRoute('receipt.public', $payment)] : null,
            'published' => ($content = Content::with('task.item', 'metaPosts.page')->find($data['content'] ?? 0)) && $content->status === ContentStatus::Published
                ? [strtolower($content->type()->label()), ($content->task?->item?->post_date ?? $content->published_at)->format('d M'), self::postLink($content)] : null,
            'files' => [($data['count'] ?? 0).' '.str('file')->plural($data['count'] ?? 0), $data['date'] ?? '', route('assets.index', ['client' => $client->id])],
            'onboarding' => $client->onboarded_at ? null : [route('onboarding.form', self::onboardingToken($client))],
            'report' => [\Carbon\Carbon::createFromFormat('Y-m-d', ($data['month'] ?? now()->format('Y-m')).'-01')->format('F Y'),
                route('reports.monthly', ['client' => $client->id, 'month' => $data['month'] ?? null])],
            'approval' => ($what = self::waiting($client)) ? [$what, route('dashboard')] : null,
            'video' => ($rows = self::videoRows()->where('calendar.client_id', $client->id))->isNotEmpty()
                ? [$rows->count() === 1 ? 'the reel of '.$rows->first()->post_date->format('d M') : $rows->count().' reels ('.$rows->map(fn ($r) => $r->post_date->format('d M'))->implode(', ').')',
                    route('calendars.show', $rows->first()->calendar)] : null,
            'reshoot' => ($reshoot = Reshoot::open()->with('item')->find($data['reshoot'] ?? 0))
                ? ['the reel of '.$reshoot->item->post_date->format('d M'), Str::squish($reshoot->why()), route('dashboard')] : null,
            default => throw new RuntimeException('Unknown message.'),
        };
    }

    /** "the January calendar and 3 posts are" / "2 posts are" */
    private static function waiting(Client $client): ?string
    {
        $calendars = Calendar::where('client_id', $client->id)->where('status', CalendarStatus::ApproverApproved)->orderBy('month')->get();
        $posts = Content::where('status', ContentStatus::ClientReview)->whereHas('task.item.calendar', fn ($q) => $q->where('client_id', $client->id))->count();
        $parts = [];
        if ($calendars->isNotEmpty()) {
            $parts[] = 'the '.$calendars->map(fn ($c) => $c->month->format('F'))->implode(' and ').' '.str('calendar')->plural($calendars->count());
        }
        if ($posts) {
            $parts[] = $posts.' '.str('post')->plural($posts);
        }

        return $parts ? implode(' and ', $parts).(($calendars->count() + $posts) === 1 ? ' is' : ' are') : null;
    }

    /** Instagram's link when it was posted there (asked from Meta), else Facebook's; else the app's post page */
    private static function postLink(Content $content): string
    {
        $done = $content->metaPosts->where('status', 'done')->whereNotNull('post_id');
        if ($ig = $done->firstWhere('platform', 'instagram')) {
            $link = rescue(fn () => MetaGraph::get('/'.$ig->post_id, ['fields' => 'permalink', 'access_token' => $ig->page->access_token])['permalink'] ?? null, null, false);
            if ($link) {
                return $link;
            }
        }
        if ($fb = $done->firstWhere('platform', 'facebook')) {
            return 'https://www.facebook.com/'.$fb->post_id;
        }

        return route('contents.show', $content);
    }

    private static function onboardingToken(Client $client): string
    {
        $client->onboarding_token || $client->forceFill(['onboarding_token' => Str::random(32)])->saveQuietly();

        return $client->onboarding_token;
    }

    private static function rupees(float|int|string $amount): string
    {
        return 'Rs. '.number_format((float) $amount, fmod((float) $amount, 1) ? 2 : 0);
    }
}
