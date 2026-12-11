<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Support\Razorpay;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/** Settings > Payments (Admin): is Razorpay set up, test or live, and the last online payments */
class PaymentSettingsController extends Controller
{
    public function index(): View
    {
        $key = (string) config('services.razorpay.key_id');

        return view('admin.payments', [
            'ready' => Razorpay::ready(), 'test' => Razorpay::testMode(),
            'key' => $key === '' ? null : substr($key, 0, 13).'…',
            'hasSecret' => (bool) config('services.razorpay.key_secret'),
            'hasWebhookSecret' => (bool) config('services.razorpay.webhook_secret'),
            'webhookUrl' => url('/webhooks/razorpay'),
            'payments' => Payment::with('invoice.client')->whereNotNull('gateway_ref')->latest('id')->take(10)->get(),
        ]);
    }

    public function check(): RedirectResponse
    {
        $problem = Razorpay::check();

        return back()->with($problem ? 'error' : 'status', $problem ?? 'The keys work: Razorpay answered.');
    }
}
