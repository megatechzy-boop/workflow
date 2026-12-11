<?php

namespace App\Support;

use App\Enums\Role;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use RuntimeException;

/**
 * Online payment of a bill with Razorpay Checkout. The bill's "Pay online" page asks for an order of the amount still
 * due; Razorpay's answer (browser) and its webhook both end in record(), which checks the payment with Razorpay itself
 * and saves it once (gateway_ref) as a normal payment + receipt. A card / netbanking / wallet convenience fee (Razorpay's
 * "Customer pays the fee") is on top of the order: only the order amount counts against the bill.
 */
class Razorpay
{
    public static function ready(): bool
    {
        return (bool) (config('services.razorpay.key_id') && config('services.razorpay.key_secret'));
    }

    /** rzp_test_ keys: Razorpay's test mode, no real money moves */
    public static function testMode(): bool
    {
        return str_starts_with((string) config('services.razorpay.key_id'), 'rzp_test_');
    }

    /** Settings > Payments "Check keys": asks Razorpay for one order; null = the keys work, else the reason */
    public static function check(): ?string
    {
        if (! self::ready()) {
            return 'No keys in the server .env.';
        }
        try {
            $response = self::api()->get(self::url('/orders'), ['count' => 1]);
        } catch (\Throwable $e) {
            return 'Razorpay could not be reached: '.$e->getMessage();
        }

        return $response->successful() ? null : ($response->json('error.description') ?? 'Razorpay said error '.$response->status());
    }

    /** The client's "Pay online" link (no login needed; signed, so it cannot be guessed) */
    public static function payUrl(Invoice $invoice): ?string
    {
        return self::ready() && $invoice->sent_at && $invoice->open() > 0 ? URL::signedRoute('pay.show', $invoice) : null;
    }

    /** @return array{id: string, amount: int} order for the amount still due, in paise */
    public static function order(Invoice $invoice): array
    {
        $due = $invoice->load('payments')->open();
        throw_unless($invoice->sent_at && $due > 0, RuntimeException::class, 'Nothing is due on this bill.');
        $response = self::api()->post(self::url('/orders'), [
            'amount' => $due * 100, 'currency' => 'INR', 'receipt' => $invoice->number,
            'notes' => ['app' => 'workflow', 'invoice_id' => (string) $invoice->id, 'invoice' => $invoice->number, 'client' => $invoice->client->name],
        ]);
        self::fail($response);

        return ['id' => (string) $response->json('id'), 'amount' => (int) $response->json('amount')];
    }

    /** Checkout's answer in the browser: order_id|payment_id signed with our key secret */
    public static function validCheckout(string $orderId, string $paymentId, string $signature): bool
    {
        return hash_equals(hash_hmac('sha256', $orderId.'|'.$paymentId, (string) config('services.razorpay.key_secret')), $signature);
    }

    public static function validWebhook(string $body, string $signature): bool
    {
        $secret = (string) config('services.razorpay.webhook_secret');

        return $secret !== '' && hash_equals(hash_hmac('sha256', $body, $secret), $signature);
    }

    /**
     * Save a Razorpay payment on its bill, once. Asks Razorpay for the payment and its order, so nothing from the browser
     * is trusted. Returns the receipt, or null when the payment is not captured (yet) or not for a bill of this app.
     */
    public static function record(string $paymentId): ?Payment
    {
        if ($saved = Payment::where('gateway_ref', $paymentId)->first()) {
            return $saved;
        }
        $payment = self::api()->get(self::url('/payments/'.rawurlencode($paymentId)));
        self::fail($payment);
        if ($payment->json('status') !== 'captured' || ! $payment->json('order_id')) {
            return null;
        }
        $order = self::api()->get(self::url('/orders/'.rawurlencode($payment->json('order_id'))));
        self::fail($order);
        // the same Razorpay account also takes other businesses' payments: only orders made here count
        $invoice = $order->json('notes.app') === 'workflow' ? Invoice::find((int) $order->json('notes.invoice_id')) : null;
        if (! $invoice) {
            return null;
        }

        $receipt = DB::transaction(function () use ($invoice, $paymentId, $payment, $order) {
            if ($saved = Payment::where('gateway_ref', $paymentId)->lockForUpdate()->first()) {
                return [$saved, false];
            }

            return [$invoice->payments()->create([
                'date' => today(), 'amount' => intdiv((int) $order->json('amount'), 100), 'gateway_ref' => $paymentId,
                'method' => 'Razorpay · '.(['card' => 'Card', 'upi' => 'UPI', 'netbanking' => 'Netbanking', 'wallet' => 'Wallet'][$payment->json('method')] ?? ucfirst((string) $payment->json('method'))),
                'deposited_to' => 'Razorpay'.(self::testMode() ? ' (test)' : ''),
            ]), true];
        });
        [$saved, $new] = $receipt;
        if ($new) {
            Notify::send(User::where('role', Role::Admin)->where('is_active', true)->get(), 'Payment received online',
                "{$invoice->client->name} paid ₹".number_format($saved->amount)." for {$invoice->number} ({$saved->method}). Receipt {$saved->number}.",
                route('admin.billing.receipt', $saved));
        }

        return $saved;
    }

    private static function api(): PendingRequest
    {
        return Http::withBasicAuth((string) config('services.razorpay.key_id'), (string) config('services.razorpay.key_secret'))->timeout(30)->acceptJson();
    }

    private static function url(string $path): string
    {
        return rtrim((string) config('services.razorpay.api'), '/').$path;
    }

    private static function fail(\Illuminate\Http\Client\Response $response): void
    {
        if ($response->failed()) {
            throw new RuntimeException('Razorpay: '.($response->json('error.description') ?? 'error '.$response->status()));
        }
    }
}
