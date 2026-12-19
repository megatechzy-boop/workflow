<?php

namespace App\Http\Controllers;

use App\Models\AuditOrder;
use App\Models\Lead;
use App\Support\AuditSales;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Throwable;

/**
 * No Turnstile here (it fails in some in-app browsers and would stop a buyer): honeypot + throttle, and no automatic WhatsApp.
 * ₹499 Instagram audit: public form + payment (no login), and "sent" / "refunded" on the lead page
 */
class AuditController extends Controller
{
    public function form(Request $request): View
    {
        return view('audit.form', ['ad' => $this->ad($request)]);
    }

    public function submit(Request $request): RedirectResponse
    {
        if (filled($request->input('website'))) { // honeypot
            return redirect()->route('audit.form');
        }
        $phone = $request->input('phone');
        $instagram = $request->input('instagram');
        $request->merge([
            'phone' => preg_replace('/^(?:91|0)(?=\d{10}$)/', '', preg_replace('/\D/', '', is_string($phone) ? $phone : '')),
            // "@name", "instagram.com/name?igsh=…" => "name"
            'instagram' => strtolower(preg_replace(['~^(?:https?://)?(?:www\.)?instagram\.com/~i', '/^@/', '~[/?].*$~'], '', trim(is_string($instagram) ? $instagram : ''))),
        ]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'phone' => ['required', 'regex:/^[6-9]\d{9}$/'],
            'instagram' => ['required', 'regex:/^[a-z0-9._]{1,30}$/'],
            'business_type' => ['required', Rule::in(AuditOrder::BUSINESS_TYPES)],
            'budget' => ['required', Rule::in(AuditOrder::BUDGETS)],
            'timeline' => ['required', Rule::in(AuditOrder::TIMELINES)],
            'consent' => ['accepted'],
        ], [
            'name.required' => 'Enter your name.',
            'phone.required' => 'Enter your 10-digit WhatsApp number.', 'phone.regex' => 'Enter a valid 10-digit WhatsApp number.',
            'instagram.required' => 'Enter your Instagram ID.', 'instagram.regex' => 'Enter a valid Instagram ID, like my_salon.',
            'business_type.required' => 'Choose your business type.', 'budget.required' => 'Choose a budget.', 'timeline.required' => 'Choose an option.',
            'consent.accepted' => 'Please tick this box to continue.',
        ]);

        return redirect()->signedRoute('audit.pay', AuditSales::order($data, $this->ad($request)));
    }

    /** Also the way back from Cashfree (order_id): paid = on to the website's thank-you page */
    public function pay(Request $request, AuditOrder $order): View|RedirectResponse
    {
        $back = (string) $request->query('order_id');
        if ($back !== '' && ! $order->paid_at) {
            rescue(fn () => AuditSales::record($back));
            $order->refresh();
        }
        if ($order->paid_at && ! $order->refunded_at) {
            return redirect()->away(config('business.audit.thanks'));
        }

        return view('audit.pay', ['order' => $order, 'back' => $back !== '' && ! $order->paid_at, 'canPay' => AuditSales::canPay() && ! $order->paid_at,
            'checkoutUrl' => URL::signedRoute('audit.checkout', $order)]);
    }

    public function checkout(AuditOrder $order): JsonResponse
    {
        abort_unless(AuditSales::canPay(), 404);
        if ($order->paid_at) {
            return response()->json(['message' => 'This audit is already paid. Please do not pay again.'], 422);
        }
        try {
            return response()->json(AuditSales::checkout($order));
        } catch (Throwable $e) {
            report($e);

            return response()->json(['message' => 'The payment page did not open. Please try again in a little while.'], 422);
        }
    }

    public function sent(Request $request, AuditOrder $order): RedirectResponse
    {
        abort_unless($order->lead_id && Lead::visibleTo($request->user())->whereKey($order->lead_id)->exists(), 403);
        AuditSales::sent($order, $request->user());

        return back()->with('status', 'Audit marked as sent.');
    }

    public function refunded(Request $request, AuditOrder $order): RedirectResponse
    {
        abort_unless($request->user()->isAdmin() && $order->lead_id, 403);
        AuditSales::refunded($order, $request->user());

        return back()->with('status', 'Audit marked as refunded.');
    }

    /** Which ad: utm_content on the link, then the form's hidden field */
    private function ad(Request $request): ?string
    {
        $ad = $request->input('ad') ?: $request->query('utm_content');

        return is_string($ad) ? (substr(preg_replace('/[^A-Za-z0-9_-]/', '', $ad), 0, 30) ?: null) : null;
    }
}
