<x-public-layout title="Instagram Audit, ₹{{ $order->amount }}">
    <div class="card p-6 space-y-4" x-data="auditPay(@js($checkoutUrl))" @pageshow.window="busy = false">
        @if ($order->paid_at)
            <div class="p-3 rounded bg-gray-50 text-gray-700 text-sm">Is audit ka payment wapas kar diya gaya hai.</div>
        @else
            @if ($canPay && App\Support\Cashfree::testMode())
                <div class="p-3 rounded bg-amber-50 text-amber-800 text-sm">Test mode: no real money is taken.</div>
            @endif
            <p class="text-sm text-gray-600">Step 2 of 2: payment</p>
            @if ($back)
                <div class="p-3 rounded bg-amber-50 text-amber-800 text-sm">Payment abhi confirm nahi hua. Paisa kat gaya hai to dobara payment mat karo: 1 minute baad
                    <a href="{{ request()->fullUrl() }}" class="underline font-semibold">yahan check karo</a>.</div>
            @endif
            <dl class="text-sm divide-y">
                <div class="flex justify-between gap-3 py-2"><dt class="text-gray-500">Instagram</dt><dd class="font-semibold break-all">{{ '@'.$order->instagram }}</dd></div>
                <div class="flex justify-between gap-3 py-2"><dt class="text-gray-500">PDF is WhatsApp par</dt><dd class="font-semibold">{{ $order->phone }}</dd></div>
                <div class="flex justify-between items-baseline gap-3 py-2"><dt class="text-gray-500">Ek baar ka payment</dt><dd class="text-2xl font-bold">₹{{ number_format($order->amount) }}</dd></div>
            </dl>
            <a href="{{ route('audit.form', array_filter(['ad' => $order->ad])) }}" class="text-sm text-brand-700 underline inline-block">Details galat hain? Badlo</a>
            @if ($canPay)
                <button type="button" @click="pay()" :disabled="busy" class="w-full min-h-[48px] rounded-xl bg-brand-600 text-white font-semibold disabled:opacity-60"
                    x-text="busy ? 'Khul raha hai…' : 'Pay ₹{{ number_format($order->amount) }}'">Pay ₹{{ number_format($order->amount) }}</button>
                <p x-show="note" x-cloak x-text="note" class="text-sm font-medium text-red-700" role="status"></p>
                <p class="text-xs text-gray-500">Payment Cashfree ke secure page par hota hai. PDF 48 ghante mein WhatsApp par. Time par na mile to poora ₹{{ $order->amount }} wapas.
                    <a href="https://www.megatechzy.com/audit/terms.html" class="underline" target="_blank" rel="noopener">Terms aur refund</a></p>
                <script src="https://sdk.cashfree.com/js/v3/cashfree.js" defer></script>
            @else
                <div class="p-3 rounded bg-amber-50 text-amber-800 text-sm">Online payment abhi band hai. Aapki details mil gayi hain, hum WhatsApp par message karenge.</div>
            @endif
        @endif
    </div>
    <script>
        function auditPay(url) {
            return {
                busy: false, note: '',
                async pay() {
                    if (!window.Cashfree) { this.note = 'Payment page load nahi hua. Internet check karke dobara try karo.'; return; }
                    this.busy = true; this.note = '';
                    const fail = (text) => { this.busy = false; this.note = text || 'Payment shuru nahi hua. Dobara try karo.'; };
                    try {
                        const answer = await fetch(url, { method: 'POST', headers: { Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content } });
                        const order = await answer.json();
                        if (!answer.ok) { return fail(order.session ? '' : order.message); }
                        // Cashfree's own page opens in this tab and comes back to this page (return_url)
                        const result = await Cashfree({ mode: order.mode }).checkout({ paymentSessionId: order.session, redirectTarget: '_self' });
                        if (result && result.error) { fail(result.error.message); }
                    } catch (e) { fail(); }
                },
            };
        }
    </script>
</x-public-layout>
