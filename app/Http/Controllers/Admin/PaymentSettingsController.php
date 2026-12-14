<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Support\Cashfree;
use App\Support\OnlinePay;
use App\Support\Razorpay;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/** Settings > Payments (Admin): which payment company is on, test or live, and the last online payments */
class PaymentSettingsController extends Controller
{
    public function index(): View
    {
        return view('admin.payments', [
            'gateway' => OnlinePay::gateway(), 'test' => OnlinePay::testMode(),
            'cashfreeId' => $this->short(config('services.cashfree.app_id')), 'cashfreeSecret' => (bool) config('services.cashfree.secret'),
            'razorpayId' => $this->short(config('services.razorpay.key_id')), 'razorpaySecret' => (bool) config('services.razorpay.key_secret'),
            'hasWebhookSecret' => (bool) config('services.razorpay.webhook_secret'),
            'webhookUrl' => url('/webhooks/razorpay'),
            'payments' => Payment::with('invoice.client')->whereNotNull('gateway_ref')->latest('id')->take(10)->get(),
        ]);
    }

    public function check(): RedirectResponse
    {
        $cashfree = OnlinePay::gateway() === 'cashfree';
        $problem = $cashfree ? Cashfree::check() : Razorpay::check();

        return back()->with($problem ? 'error' : 'status', $problem ?? 'The keys work: '.($cashfree ? 'Cashfree' : 'Razorpay').' answered.');
    }

    private function short(?string $key): ?string
    {
        return $key ? substr($key, 0, 13).'…' : null;
    }
}
