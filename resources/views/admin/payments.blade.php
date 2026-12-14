<x-app-layout>
    <x-slot name="header">
        <h2 class="font-bold text-2xl text-gray-900 tracking-tight">Payments</h2>
    </x-slot>

    <div class="py-8">
        <div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4">
            @if (session('status'))
                <div class="p-3 rounded bg-green-50 text-green-800 text-sm">{{ session('status') }}</div>
            @endif
            @if (session('error'))
                <div class="p-3 rounded bg-red-50 text-red-700 text-sm">{{ session('error') }}</div>
            @endif

            <div class="card p-4 space-y-3">
                <div class="flex items-center justify-between gap-3">
                    <div>
                        <div class="font-semibold text-gray-900">Clients pay bills online{{ $gateway ? ' with '.ucfirst($gateway) : '' }}</div>
                        <div class="text-sm text-gray-500">"Pay online" on a sent bill with money due (Customer's Home + bill, your bill page, WhatsApp bill).</div>
                    </div>
                    @if (! $gateway)
                        <span class="shrink-0 px-2 py-0.5 rounded-full text-xs font-medium bg-gray-100 text-gray-700">Off</span>
                    @elseif ($test)
                        <span class="shrink-0 px-2 py-0.5 rounded-full text-xs font-medium bg-amber-100 text-amber-800">Test mode</span>
                    @else
                        <span class="shrink-0 px-2 py-0.5 rounded-full text-xs font-medium bg-green-100 text-green-800">Live</span>
                    @endif
                </div>

                @if (! $gateway)
                    <div class="p-3 rounded bg-amber-50 text-amber-800 text-sm">Off: no Cashfree or Razorpay keys in the server's .env, so no client sees "Pay online".</div>
                @elseif ($test)
                    <div class="p-3 rounded bg-amber-50 text-amber-800 text-sm">Test mode: no real money moves and clients do not see "Pay online"; only your own bill page (Billing &gt; the bill) has it.
                        Pay with the test UPI ID <b>{{ $gateway === 'cashfree' ? 'testsuccess@gocash' : 'success@razorpay' }}</b>, then delete the test receipt: it marks the bill paid.</div>
                @endif

                <dl class="grid grid-cols-[auto,1fr] gap-x-4 gap-y-2 text-sm">
                    <dt class="text-gray-500">Cashfree App ID</dt>
                    <dd class="text-gray-900 break-all">{{ $cashfreeId ?? 'Not set' }}</dd>
                    <dt class="text-gray-500">Cashfree secret key</dt>
                    <dd class="{{ $cashfreeSecret ? 'text-green-700' : 'text-gray-900' }}">{{ $cashfreeSecret ? 'Set' : 'Not set' }}</dd>
                    @if ($razorpayId)
                        <dt class="text-gray-500">Razorpay key ID</dt>
                        <dd class="text-gray-900 break-all">{{ $razorpayId }}{{ $gateway === 'cashfree' ? ' (not used: Cashfree is on)' : '' }}</dd>
                        <dt class="text-gray-500">Razorpay key secret</dt>
                        <dd class="{{ $razorpaySecret ? 'text-green-700' : 'text-red-700' }}">{{ $razorpaySecret ? 'Set' : 'Not set' }}</dd>
                        <dt class="text-gray-500">Razorpay webhook secret</dt>
                        <dd class="{{ $hasWebhookSecret ? 'text-green-700' : 'text-red-700' }}">{{ $hasWebhookSecret ? 'Set' : 'Not set: a payment is saved only when the client\'s page comes back' }}</dd>
                    @endif
                </dl>

                @if ($gateway)
                    <form method="POST" action="{{ route('admin.payments.check') }}">
                        @csrf
                        <button class="inline-flex items-center px-3 min-h-[40px] rounded-xl border border-brand-300 text-brand-700 text-sm font-semibold hover:bg-brand-50">Check keys</button>
                    </form>
                @endif
            </div>

            <div class="card p-4 space-y-2 text-sm">
                <div class="font-semibold text-gray-900">Set up Cashfree</div>
                <ol class="list-decimal pl-5 space-y-1 text-gray-700">
                    <li>Cashfree dashboard: <b>Switch to Test</b> (top right) → Payment Gateway → Developers → API Keys.</li>
                    <li>Put CASHFREE_APP_ID and CASHFREE_SECRET_KEY in the server's .env (never in chat or git), then press Check keys here.</li>
                    <li>Before going live: Developers → Whitelisting → Add New → <b>{{ url('/') }}</b>, and wait for Cashfree's approval.</li>
                    <li>Going live: <b>Switch to Prod</b>, generate the live keys and change the 2 values.</li>
                </ol>
                <p class="text-gray-500">No webhook has to be added there: the app sends its address with every payment.</p>
            </div>

            <details class="card p-4 text-sm">
                <summary class="font-semibold text-gray-900 cursor-pointer">Razorpay instead (used only when there are no Cashfree keys)</summary>
                <ol class="list-decimal pl-5 space-y-1 text-gray-700 mt-2">
                    <li>Test Mode on (top) → Account &amp; Settings → API Keys → Generate key.</li>
                    <li>Webhooks → Add new webhook: URL below, event <b>payment.captured</b>, your own secret.</li>
                    <li>Put RAZORPAY_KEY_ID, RAZORPAY_KEY_SECRET and RAZORPAY_WEBHOOK_SECRET in the server's .env (never in chat or git).</li>
                    <li>Going live: do the same with Test Mode off (live keys + a live webhook) and change the 3 values.</li>
                </ol>
                <div class="flex items-center gap-2 mt-2" x-data="{ copied: false }">
                    <code class="flex-1 min-w-0 px-2 py-1.5 rounded bg-gray-100 text-gray-800 text-xs break-all">{{ $webhookUrl }}</code>
                    <button type="button" class="shrink-0 px-3 py-1.5 rounded border border-gray-300 text-xs text-gray-700 hover:bg-gray-50"
                        @click="navigator.clipboard.writeText(@js($webhookUrl)).then(() => copied = true)" x-text="copied ? 'Copied' : 'Copy'"></button>
                </div>
                <p class="text-gray-500 mt-2">UPI is free for the client. A card / netbanking fee is added by Razorpay only if "Customer pays the fee" is on there (whole account); the bill counts only its own amount.</p>
            </details>

            <div class="card p-4">
                <div class="font-semibold text-gray-900 mb-2">Last online payments</div>
                @forelse ($payments as $p)
                    <a href="{{ route('admin.billing.receipt', $p) }}" class="flex items-center justify-between gap-3 py-2 border-t first:border-t-0 text-sm hover:bg-gray-50">
                        <span class="min-w-0">
                            <span class="block font-medium text-gray-900 truncate">{{ $p->invoice->client->name }} · {{ $p->invoice->number }}</span>
                            <span class="block text-xs text-gray-500">{{ $p->number }} · {{ $p->date->format('d M Y') }} · {{ $p->method }}{{ str_contains((string) $p->deposited_to, 'test') ? ' · test' : '' }}</span>
                        </span>
                        <span class="shrink-0 font-semibold text-gray-900">₹{{ number_format($p->amount) }}</span>
                    </a>
                @empty
                    <p class="text-sm text-gray-500">No online payments yet.</p>
                @endforelse
            </div>
        </div>
    </div>
</x-app-layout>
