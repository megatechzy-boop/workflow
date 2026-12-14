<?php

namespace App\Support;

use App\Models\Invoice;
use App\Models\Payment;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Online payment of a bill on Cashfree's own checkout page. The client comes back to the bill's pay page (return_url) and
 * Cashfree also calls our webhook (notify_url, sent with each order, so nothing is set up in its dashboard). Both end in
 * record(), which asks Cashfree itself and saves the payment once. Only the order amount counts against the bill.
 */
class Cashfree
{
    private const VERSION = '2025-01-01';

    private const METHODS = [
        'upi' => 'UPI', 'upi_ppi' => 'UPI', 'upi_credit_card' => 'UPI credit card', 'credit_card' => 'Credit card', 'debit_card' => 'Debit card',
        'prepaid_card' => 'Prepaid card', 'net_banking' => 'Netbanking', 'wallet' => 'Wallet', 'credit_card_emi' => 'Card EMI', 'debit_card_emi' => 'Card EMI',
    ];

    public static function ready(): bool
    {
        return (bool) (config('services.cashfree.app_id') && config('services.cashfree.secret'));
    }

    /** Keys from the dashboard's Test environment (the App ID starts with TEST): no real money moves */
    public static function testMode(): bool
    {
        return str_starts_with((string) config('services.cashfree.app_id'), 'TEST');
    }

    /** Settings > Payments "Check keys": null = the keys work, else the reason */
    public static function check(): ?string
    {
        if (! self::ready()) {
            return 'No keys in the server .env.';
        }
        try {
            // an order that cannot exist: good keys answer "not found", bad ones "authentication failed"
            $response = self::api()->get(self::url('/orders/wf_key_check'));
        } catch (\Throwable $e) {
            return 'Cashfree could not be reached: '.$e->getMessage();
        }

        return $response->successful() || $response->status() === 404 ? null : 'Cashfree: '.($response->json('message') ?? 'error '.$response->status());
    }

    /** @return array{session: string, mode: string} a checkout for the amount still due */
    public static function order(Invoice $invoice): array
    {
        $due = $invoice->load('payments', 'client')->open();
        throw_unless($invoice->sent_at && $due > 0, RuntimeException::class, 'Nothing is due on this bill.');
        $id = "wf_{$invoice->id}_".Str::lower(Str::random(12));
        $webhook = url('/webhooks/cashfree');
        $client = $invoice->client;
        $response = self::api()->post(self::url('/orders'), [
            'order_id' => $id, 'order_amount' => $due, 'order_currency' => 'INR',
            'customer_details' => array_filter([
                'customer_id' => "client_{$client->id}",
                // Cashfree needs a phone number: a client without one goes with the company's
                'customer_phone' => self::phone($client->phone) ?? self::phone(config('business.phone')),
                'customer_name' => Str::limit($client->name, 90, ''),
                'customer_email' => $client->contact_email,
            ]),
            'order_meta' => array_filter([
                'return_url' => URL::signedRoute('pay.show', ['invoice' => $invoice, 'order_id' => $id]),
                'notify_url' => str_starts_with($webhook, 'https://') ? $webhook : null,
            ]),
            'order_note' => "Bill {$invoice->number}",
        ]);
        self::fail($response);

        return ['session' => (string) $response->json('payment_session_id'), 'mode' => self::testMode() ? 'sandbox' : 'production'];
    }

    /** x-webhook-signature = base64(HMAC-SHA256(timestamp + raw body, secret key)) */
    public static function validWebhook(string $body, string $timestamp, string $signature): bool
    {
        $secret = (string) config('services.cashfree.secret');

        return $secret !== '' && hash_equals(base64_encode(hash_hmac('sha256', $timestamp.$body, $secret, true)), $signature);
    }

    /**
     * Save the paid order on its bill, once. Null when it is not paid (yet) or not an order of this app:
     * order ids made here are wf_{invoice id}_{random}.
     */
    public static function record(string $orderId): ?Payment
    {
        $invoice = preg_match('/^wf_(\d+)_[a-z0-9]{12}$/', $orderId, $m) ? Invoice::find((int) $m[1]) : null;
        if (! $invoice) {
            return null;
        }
        $order = self::api()->get(self::url('/orders/'.$orderId));
        self::fail($order);
        if ($order->json('order_status') !== 'PAID') {
            return null;
        }
        $payments = self::api()->get(self::url("/orders/{$orderId}/payments"));
        self::fail($payments);
        $paid = collect($payments->json())->firstWhere('payment_status', 'SUCCESS');
        if (! $paid) {
            return null;
        }
        $group = (string) ($paid['payment_group'] ?? '');

        return OnlinePay::save($invoice, 'cf_'.$paid['cf_payment_id'], (int) round((float) $order->json('order_amount')),
            'Cashfree · '.(self::METHODS[$group] ?? Str::headline($group)), 'Cashfree'.(self::testMode() ? ' (test)' : ''));
    }

    private static function phone(?string $phone): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $phone);

        return strlen($digits) >= 10 ? substr($digits, -10) : null;
    }

    private static function api(): PendingRequest
    {
        return Http::withHeaders([
            'x-client-id' => (string) config('services.cashfree.app_id'), 'x-client-secret' => (string) config('services.cashfree.secret'),
            'x-api-version' => self::VERSION,
        ])->timeout(30)->acceptJson();
    }

    private static function url(string $path): string
    {
        $base = config('services.cashfree.api') ?: (self::testMode() ? 'https://sandbox.cashfree.com/pg' : 'https://api.cashfree.com/pg');

        return rtrim((string) $base, '/').$path;
    }

    private static function fail(Response $response): void
    {
        if ($response->failed()) {
            throw new RuntimeException('Cashfree: '.($response->json('message') ?? 'error '.$response->status()));
        }
    }
}
