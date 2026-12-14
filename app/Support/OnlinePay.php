<?php

namespace App\Support;

use App\Enums\Role;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;

/** "Pay online" on a bill: which payment company is used (one at a time, by the keys in the .env), the link and the receipt */
class OnlinePay
{
    /** Cashfree when its keys are set, else Razorpay when those are, else null = no "Pay online" anywhere */
    public static function gateway(): ?string
    {
        return match (true) {
            Cashfree::ready() => 'cashfree',
            Razorpay::ready() => 'razorpay',
            default => null,
        };
    }

    public static function testMode(): bool
    {
        return self::gateway() === 'cashfree' ? Cashfree::testMode() : Razorpay::testMode();
    }

    /**
     * The bill's "Pay online" link (no login needed; signed, so it cannot be guessed). With test keys a "payment" is not
     * real money but still marks the bill paid, so then only the Admin's own bill page ($admin) gets the link.
     */
    public static function url(Invoice $invoice, bool $admin = false): ?string
    {
        return self::gateway() && ($admin || ! self::testMode()) && $invoice->sent_at && $invoice->open() > 0
            ? URL::signedRoute('pay.show', $invoice) : null;
    }

    /** One receipt per gateway payment, and the Admins are told once */
    public static function save(Invoice $invoice, string $ref, int $amount, string $method, string $account): Payment
    {
        [$payment, $new] = DB::transaction(function () use ($invoice, $ref, $amount, $method, $account) {
            Invoice::whereKey($invoice->id)->lockForUpdate()->first(); // the page and the webhook may come at the same moment
            if ($saved = Payment::where('gateway_ref', $ref)->first()) {
                return [$saved, false];
            }

            return [$invoice->payments()->create([
                'date' => today(), 'amount' => $amount, 'gateway_ref' => $ref, 'method' => $method, 'deposited_to' => $account,
            ]), true];
        });
        if ($new) {
            Notify::send(User::where('role', Role::Admin)->where('is_active', true)->get(), 'Payment received online',
                "{$invoice->client->name} paid ₹".number_format($payment->amount)." for {$invoice->number} ({$payment->method}). Receipt {$payment->number}.",
                route('admin.billing.receipt', $payment));
        }

        return $payment;
    }
}
