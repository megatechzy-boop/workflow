<?php

namespace App\Support;

use App\Models\Invoice;
use App\Models\Lead;
use App\Models\LeadFollowUp;
use App\Models\Payment;
use App\Models\User;
use App\Models\WhatsAppChat;
use App\Models\WhatsAppMessage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

/** The app's own WhatsApp sends from the company number: lead welcome, follow-up reminder, invoice / receipt PDF, payment reminder */
class WhatsAppSend
{
    /** The chat of this phone number (made if new); a number the team writes to is a business chat, not a personal contact */
    public static function chatFor(string $phone, ?string $name = null): WhatsAppChat
    {
        $waId = WhatsAppChat::normalise($phone);
        throw_if(strlen($waId) < 11 || strlen($waId) > 15, RuntimeException::class, 'The phone number is not a full WhatsApp number.');
        $chat = WhatsAppChat::firstOrCreate(['wa_id' => $waId], ['name' => $name]);
        $chat->is_phone_contact && $chat->update(['is_phone_contact' => false]);

        return $chat;
    }

    /** Lead's chat in the inbox (the lead page's WhatsApp button for people with the inbox) */
    public static function leadChat(Lead $lead): WhatsAppChat
    {
        $chat = self::chatFor($lead->phone, $lead->name);
        $lead->whatsapp_chat_id === $chat->id || $lead->forceFill(['whatsapp_chat_id' => $chat->id])->saveQuietly();

        return $chat;
    }

    /** New website / hand-added lead: the welcome template, once, after the page has answered (never breaks the enquiry) */
    public static function welcomeLater(Lead $lead): void
    {
        if (! WhatsApp::ready() || $lead->duplicate_of_id || ! in_array($lead->channel, ['website', 'manual'], true)) {
            return;
        }
        $done = false; // terminating callbacks can run again in a long-lived app (tests): send once
        app()->terminating(function () use ($lead, &$done) {
            if ($done) {
                return;
            }
            $done = true;
            $template = WhatsAppTemplates::approved(WhatsAppTemplates::WELCOME);
            if (! $template) {
                return; // not made or not approved yet: nothing to send
            }
            try {
                WhatsApp::sendTemplate(self::leadChat($lead), $template, [self::firstName($lead->name), self::topic($lead)], null, null);
                $lead->log('whatsapp', 'WhatsApp welcome sent');
            } catch (Throwable $e) {
                $lead->log('whatsapp', 'WhatsApp welcome not sent: '.$e->getMessage());
            }
        });
    }

    /** "Send reminder" on an open follow-up that is still ahead */
    public static function reminder(LeadFollowUp $followUp, User $by): WhatsAppMessage
    {
        throw_if($followUp->done_at || $followUp->due_at->isPast(), RuntimeException::class, 'Only a follow-up still ahead can be reminded.');
        $template = WhatsAppTemplates::approved(WhatsAppTemplates::REMINDER)
            ?? throw new RuntimeException('The follow-up reminder template is not approved yet (Settings > WhatsApp).');
        $lead = $followUp->lead;
        $message = WhatsApp::sendTemplate(self::leadChat($lead), $template, [self::firstName($lead->name),
            strtolower(LeadFollowUp::TYPES[$followUp->type] ?? 'call'), $followUp->due_at->format('d M, h:i a'), self::topic($lead)], null, $by);
        $lead->log('whatsapp', 'WhatsApp reminder sent for the '.strtolower(LeadFollowUp::TYPES[$followUp->type] ?? 'follow-up').' on '.$followUp->due_at->format('d M, h:i a'), $by);

        return $message;
    }

    /** Invoice / receipt PDF (made in the browser) to the client's phone: as a file inside 24 hours, else with the bill template */
    public static function bill(Invoice|Payment $doc, UploadedFile $pdf, User $by): string
    {
        $invoice = $doc instanceof Payment ? $doc->invoice : $doc;
        $client = $invoice->client;
        throw_unless($client->phone, RuntimeException::class, 'This client has no phone number (Clients > Edit).');
        $chat = self::chatFor($client->phone, $client->name);
        $kind = $doc instanceof Payment ? 'payment receipt' : 'invoice';
        $amount = 'Rs. '.number_format((float) $doc->amount, 2);

        if ($chat->windowEndsAt()) {
            $pay = $doc instanceof Invoice ? Razorpay::payUrl($doc) : null;
            WhatsApp::sendFile($chat, $pdf, ucfirst($kind).' '.$doc->number.' · '.$amount.($pay ? "\nPay online (UPI free): ".$pay : ''), $by);

            return ucfirst($kind)." sent on WhatsApp to {$client->name}.";
        }
        $template = WhatsAppTemplates::approved(WhatsAppTemplates::BILL)
            ?? throw new RuntimeException('The client has not written in the last 24 hours, and the invoice / receipt template is not approved yet (Settings > WhatsApp).');
        WhatsApp::sendTemplate($chat, $template, [$client->name, $kind, $doc->number, $amount], $pdf, $by);

        return ucfirst($kind)." sent on WhatsApp to {$client->name}.";
    }

    /**
     * Daily payment reminders (Billing::remind picks the bills and the days): the template to each client's phone, at most
     * once a day per bill. Returns the line for the Admin's summary; null while WhatsApp or the template is not ready.
     *
     * @param  Collection<int, Invoice>  $bills
     */
    public static function paymentReminders(Collection $bills): ?string
    {
        if ($bills->isEmpty() || ! WhatsApp::ready() || ! ($template = WhatsAppTemplates::approved(WhatsAppTemplates::PAYMENT))) {
            return null;
        }
        $sent = 0;
        $failed = [];
        foreach ($bills as $bill) {
            $key = "payment-reminder-{$bill->id}-".today()->toDateString();
            if (! Cache::add($key, true, now()->endOfDay())) {
                continue; // the command was run again today
            }
            try {
                throw_unless($bill->client->phone, RuntimeException::class, 'no phone number');
                $late = (int) $bill->due_date->diffInDays(today(), false);
                $due = $bill->due_date->format('d M Y').match (true) {
                    $late < 0 => '',
                    $late === 0 => ' (today)',
                    default => ' ('.$late.' '.str('day')->plural($late).' overdue)',
                };
                WhatsApp::sendTemplate(self::chatFor($bill->client->phone, $bill->client->name), $template,
                    [$bill->client->name, $bill->number, 'Rs. '.number_format($bill->due()), $due], null, null);
                $sent++;
            } catch (Throwable $e) {
                Cache::forget($key);
                $failed[] = $bill->client->name.' ('.rtrim($e->getMessage(), '.').')';
            }
        }

        return "WhatsApp: $sent sent".($failed ? ', not sent: '.implode(', ', $failed) : '').'.';
    }

    private static function firstName(string $name): string
    {
        return trim(strtok(trim($name), ' ') ?: $name) ?: 'there';
    }

    /** What the lead asked about, for the message */
    private static function topic(Lead $lead): string
    {
        $needs = array_filter((array) $lead->needs);

        return $needs ? implode(', ', array_slice($needs, 0, 3)) : 'your business';
    }
}
