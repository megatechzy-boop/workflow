@php($cashfree = $gateway === 'cashfree')
@php($company = $cashfree ? 'Cashfree' : 'Razorpay')
<x-public-layout title="Pay bill {{ $invoice->number }}">
    <div class="card p-6 space-y-4" x-data="payBill(@js(['orderUrl' => $orderUrl, 'doneUrl' => $doneUrl, 'key' => $key,
        'name' => config('business.name'), 'bill' => $invoice->number, 'client' => $invoice->client->name,
        'email' => $invoice->client->contact_email, 'phone' => $invoice->client->phone, 'invoiceId' => $invoice->id]))">
        @if ($test)
            <div class="p-3 rounded bg-amber-50 text-amber-800 text-sm">Test mode: no real money is taken. Use {{ $company }}'s test card or UPI ID.</div>
        @endif
        <div>
            <div class="text-sm text-gray-500">{{ config('business.name') }} · Bill {{ $invoice->number }}</div>
            <div class="font-semibold text-gray-900">{{ $invoice->client->name }}</div>
        </div>

        @if ($receipt)
            <div class="p-3 rounded bg-green-50 text-green-800 text-sm">Thank you! ₹{{ number_format($receipt->amount) }} received. Receipt {{ $receipt->number }}.</div>
        @elseif ($back && $due > 0)
            <div class="p-3 rounded bg-amber-50 text-amber-800 text-sm">We have not received the payment yet. If money has left your account, do not pay again: the bill is updated by itself in a few minutes. Otherwise you can try again below.</div>
        @endif

        @if ($due > 0)
            <div class="flex items-baseline justify-between border-t pt-4">
                <span class="text-gray-600">Amount due</span>
                <span class="text-2xl font-bold text-gray-900">₹{{ number_format($due) }}</span>
            </div>
            @if ($cashfree)
                <p class="text-sm text-gray-600">Pay by UPI, card or netbanking. Any extra charge is shown before you pay.</p>
            @else
            <ul class="text-sm text-gray-600 space-y-1">
                <li><span class="font-semibold text-green-700">UPI: no extra charge.</span></li>
                <li>Card, netbanking or wallet: Razorpay's convenience fee is added and shown before you pay.</li>
            </ul>
            @endif
            <template x-if="!paid">
                <button type="button" @click="pay()" :disabled="busy"
                    class="w-full min-h-[48px] rounded-xl bg-brand-600 text-white font-semibold disabled:opacity-60"
                    x-text="busy ? 'Opening {{ $company }}…' : 'Pay ₹{{ number_format($due) }}'"></button>
            </template>
        @else
            <div class="p-3 rounded bg-green-50 text-green-800 text-sm">This bill is fully paid. Thank you!</div>
        @endif
        <p x-show="note" x-cloak x-text="note" class="text-sm font-medium" :class="paid ? 'text-green-700' : 'text-red-700'" role="status"></p>
        <p class="text-xs text-gray-500">Payments are processed securely by {{ $company }}. We never see your card or bank details.
            <a href="https://www.megatechzy.com/terms" class="underline" target="_blank" rel="noopener">Terms</a> ·
            <a href="https://www.megatechzy.com/refund-policy" class="underline" target="_blank" rel="noopener">Refund policy</a></p>
    </div>

    <script src="{{ $cashfree ? 'https://sdk.cashfree.com/js/v3/cashfree.js' : 'https://checkout.razorpay.com/v1/checkout.js' }}" defer></script>
    <script>
        function payBill(cfg) {
            const post = (url, body) => fetch(url, { method: 'POST', body: JSON.stringify(body || {}), headers: {
                'Content-Type': 'application/json', Accept: 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content } })
                .then(async (r) => ({ ok: r.ok, data: await r.json().catch(() => ({})) }));
            @if ($cashfree)
            return {
                busy: false, paid: false, note: '',
                // Cashfree's own page opens in this tab and comes back here (return_url): also works inside WhatsApp's browser
                async pay() {
                    if (!window.Cashfree) { this.note = 'Cashfree did not load. Check the internet and try again.'; return; }
                    this.busy = true; this.note = '';
                    const order = await post(cfg.orderUrl).catch(() => ({ ok: false, data: {} }));
                    if (!order.ok) { this.busy = false; this.note = order.data.message || 'Could not start the payment. Try again.'; return; }
                    const result = await Cashfree({ mode: order.data.mode }).checkout({ paymentSessionId: order.data.session, redirectTarget: '_self' });
                    if (result && result.error) { this.busy = false; this.note = result.error.message || 'Could not open the payment page. Try again.'; }
                },
                // the browser's Back button may show this page as it was left, with the button still off
                init() { window.addEventListener('pageshow', (e) => { if (e.persisted) this.busy = false; }); },
            };
            @else
            return {
                busy: false, paid: false, note: '',
                async pay() {
                    if (!window.Razorpay) { this.note = 'Razorpay did not load. Check the internet and try again.'; return; }
                    this.busy = true; this.note = '';
                    const order = await post(cfg.orderUrl).catch(() => ({ ok: false, data: {} }));
                    if (!order.ok) { this.busy = false; this.note = order.data.message || 'Could not start the payment. Try again.'; return; }
                    const rzp = new Razorpay({
                        key: cfg.key, order_id: order.data.id, amount: order.data.amount, currency: 'INR',
                        name: cfg.name, description: 'Bill ' + cfg.bill,
                        prefill: { name: cfg.client, email: cfg.email || '', contact: cfg.phone || '' },
                        notes: { app: 'workflow', invoice_id: String(cfg.invoiceId) },
                        theme: { color: '#0A7A6C' },
                        modal: { ondismiss: () => { this.busy = false; } },
                        handler: async (answer) => {
                            const done = await post(cfg.doneUrl, answer).catch(() => ({ ok: false, data: {} }));
                            this.busy = false;
                            this.paid = done.ok;
                            this.note = done.data.message || (done.ok ? 'Paid. Thank you!' : 'Razorpay took the payment but we could not confirm it yet. Your receipt will come shortly; do not pay again.');
                        },
                    });
                    rzp.on('payment.failed', (e) => { this.note = 'Payment failed: ' + ((e.error && e.error.description) || 'try again'); });
                    rzp.open();
                },
            };
            @endif
        }
    </script>
</x-public-layout>
