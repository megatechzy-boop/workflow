<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Support\AuditSales;
use App\Support\Cashfree;
use App\Support\OnlinePay;
use App\Support\Razorpay;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\URL;
use Illuminate\View\View;
use Throwable;

/** The client's "Pay online" page for a bill (signed link, no login) + the webhooks of Cashfree and Razorpay */
class PayController extends Controller
{
    public function show(Request $request, Invoice $invoice): View
    {
        abort_unless($invoice->sent_at && OnlinePay::gateway(), 404);
        // back from Cashfree's page: save the payment now, or say it is not confirmed
        $back = (string) $request->query('order_id');
        $receipt = $back !== '' ? rescue(fn () => Cashfree::record($back)) : null;

        return view('pay.show', ['invoice' => $invoice->load('client', 'payments'), 'due' => $invoice->open(),
            'orderUrl' => URL::signedRoute('pay.order', $invoice), 'doneUrl' => URL::signedRoute('pay.done', $invoice),
            'key' => config('services.razorpay.key_id'), 'test' => OnlinePay::testMode(), 'gateway' => OnlinePay::gateway(),
            'back' => $back !== '', 'receipt' => $receipt]);
    }

    public function order(Invoice $invoice): JsonResponse
    {
        abort_unless(OnlinePay::gateway(), 404);
        try {
            return response()->json(OnlinePay::gateway() === 'cashfree' ? Cashfree::order($invoice) : Razorpay::order($invoice));
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /** Razorpay's Checkout said "paid": check the signature, then Razorpay itself, and save the receipt */
    public function done(Request $request, Invoice $invoice): JsonResponse
    {
        $data = $request->validate([
            'razorpay_order_id' => ['required', 'string', 'max:40'],
            'razorpay_payment_id' => ['required', 'string', 'max:40'],
            'razorpay_signature' => ['required', 'string', 'max:128'],
        ]);
        abort_unless(Razorpay::validCheckout($data['razorpay_order_id'], $data['razorpay_payment_id'], $data['razorpay_signature']), 422, 'The payment could not be checked.');
        try {
            $receipt = Razorpay::record($data['razorpay_payment_id']);
        } catch (Throwable $e) {
            report($e);
            $receipt = null;
        }

        return response()->json($receipt && $receipt->invoice_id === $invoice->id
            ? ['message' => "Thank you! ₹".number_format($receipt->amount)." received. Receipt {$receipt->number}.", 'paid' => true]
            : ['message' => 'Payment received by Razorpay. Your receipt will be ready in a few minutes.', 'paid' => true]);
    }

    /** Cashfree calls this for every order made here (notify_url), signed with the secret key */
    public function cashfreeWebhook(Request $request): Response
    {
        abort_unless(Cashfree::validWebhook($request->getContent(), (string) $request->header('x-webhook-timestamp'), (string) $request->header('x-webhook-signature')), 401);
        if ($request->input('type') === 'PAYMENT_SUCCESS_WEBHOOK') {
            $id = (string) $request->input('data.order.order_id');
            str_starts_with($id, 'wfa_') ? AuditSales::record($id) : Cashfree::record($id); // a failure here makes Cashfree try again later
        }

        return response('ok');
    }

    /** Razorpay webhook (Dashboard > Webhooks: payment.captured), signed with RAZORPAY_WEBHOOK_SECRET */
    public function webhook(Request $request): Response
    {
        abort_unless(Razorpay::validWebhook($request->getContent(), (string) $request->header('X-Razorpay-Signature')), 401);
        $payment = $request->input('payload.payment.entity', []);
        if ($request->input('event') === 'payment.captured' && ($id = $payment['id'] ?? null) && ($payment['notes']['app'] ?? null) === 'workflow') {
            Razorpay::record((string) $id); // a failure here makes Razorpay try again later
        }

        return response('ok');
    }
}
