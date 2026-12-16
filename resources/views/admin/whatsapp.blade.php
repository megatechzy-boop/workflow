<x-app-layout>
    <x-slot name="header">
        <h2 class="font-bold text-2xl text-gray-900 tracking-tight">WhatsApp</h2>
    </x-slot>

    <div class="py-8">
        <div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4">
            @if (session('status'))
                <div class="p-3 rounded bg-green-50 text-green-800 text-sm">{{ session('status') }}</div>
            @endif
            @if ($errors->any())
                <div class="p-3 rounded bg-red-50 text-red-700 text-sm">{{ $errors->first() }}</div>
            @endif

            <div class="card p-4 space-y-2">
                <h3 class="font-semibold text-gray-900">Company number</h3>
                @if (! $ready)
                    <p class="text-sm text-amber-700">Not set up. Put WHATSAPP_TOKEN, WHATSAPP_WABA_ID, WHATSAPP_PHONE_ID and WHATSAPP_VERIFY_TOKEN in the server .env.</p>
                @elseif ($error)
                    <p class="text-sm text-red-700">Meta said: {{ $error }}</p>
                @else
                    <dl class="grid grid-cols-2 gap-x-4 gap-y-1 text-sm">
                        <dt class="text-gray-500">Number</dt><dd class="text-gray-900">{{ $info['display_phone_number'] ?? '-' }}</dd>
                        <dt class="text-gray-500">Name</dt><dd class="text-gray-900">{{ $info['verified_name'] ?? '-' }}</dd>
                        <dt class="text-gray-500">Quality</dt><dd class="text-gray-900">{{ $info['quality_rating'] ?? '-' }}</dd>
                        <dt class="text-gray-500">WhatsApp app too</dt>
                        <dd class="{{ ($info['is_on_biz_app'] ?? false) ? 'text-green-700' : 'text-amber-700' }}">{{ ($info['is_on_biz_app'] ?? false) ? 'Yes (phone + Web keep working)' : 'No / unknown' }}</dd>
                    </dl>
                @endif
                <p class="text-sm text-gray-600">{{ $chats }} chat(s). Last message in: {{ $lastIn ? \Illuminate\Support\Carbon::parse($lastIn)->diffForHumans() : 'none yet' }}.</p>
            </div>

            @if ($ready)
                {{-- What Meta charged (pricing_analytics) + the app's automatic client messages --}}
                <div class="card p-4 space-y-4">
                    <div>
                        <h3 class="font-semibold text-gray-900">Spend</h3>
                        <p class="text-xs text-gray-500">From Meta, before GST. Meta's numbers come 1–2 days late. The real bill: Meta Business Suite &gt; Billing.</p>
                    </div>
                    @if ($spendError)
                        <p class="text-sm text-red-700">Meta said: {{ $spendError }}</p>
                    @endif
                    <div class="grid sm:grid-cols-2 gap-3">
                        @foreach ($spend as $label => $s)
                            @php($money = fn ($v) => ($s['currency'] === 'INR' ? '₹' : $s['currency'].' ').number_format($v, 2))
                            <div class="rounded-xl border border-gray-200 p-3 space-y-2">
                                <p class="text-xs font-semibold uppercase tracking-wide text-gray-500">{{ $label }}</p>
                                <p class="text-2xl font-bold text-gray-900 tabular-nums">{{ $money($s['cost']) }}</p>
                                <p class="text-sm text-gray-600">{{ number_format($s['paid']) }} paid · {{ number_format($s['free']) }} free {{ str('message')->plural($s['paid'] + $s['free']) }}</p>
                                @if ($s['categories'])
                                    <table class="w-full text-sm">
                                        <thead><tr class="text-left text-xs text-gray-500"><th class="font-medium py-1">Type</th><th class="font-medium text-right">Paid</th><th class="font-medium text-right">Free</th><th class="font-medium text-right">Cost</th></tr></thead>
                                        <tbody class="divide-y divide-gray-100">
                                            @foreach ($s['categories'] as $category => $row)
                                                <tr class="{{ $category === 'Marketing' && $row['paid'] ? 'text-amber-700' : 'text-gray-800' }}">
                                                    <td class="py-1">{{ $category }}</td>
                                                    <td class="text-right tabular-nums">{{ $row['paid'] }}</td>
                                                    <td class="text-right tabular-nums">{{ $row['free'] }}</td>
                                                    <td class="text-right tabular-nums">{{ $money($row['cost']) }}</td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                @else
                                    <p class="text-sm text-gray-500">No messages yet.</p>
                                @endif
                            </div>
                        @endforeach
                    </div>

                    <div class="space-y-2">
                        <p class="text-sm font-semibold text-gray-900">Automatic messages to clients this month</p>
                        @if ($perClient->isEmpty())
                            <p class="text-sm text-gray-500">None sent yet this month.</p>
                        @else
                            <ul class="divide-y divide-gray-100 text-sm">
                                @foreach ($perClient as $row)
                                    <li class="py-2 flex items-start justify-between gap-3">
                                        <div class="min-w-0">
                                            <p class="font-medium text-gray-900 truncate">{{ $row['client'] }}</p>
                                            <p class="text-xs text-gray-500">{{ collect($row['kinds'])->map(fn ($n, $k) => $n.' '.$k)->implode(' · ') }}</p>
                                        </div>
                                        <div class="text-right shrink-0">
                                            <p class="tabular-nums text-gray-900">{{ $row['count'] }}</p>
                                            <p class="text-xs text-gray-500 tabular-nums">~₹{{ number_format($row['cost'], 2) }}</p>
                                        </div>
                                    </li>
                                @endforeach
                            </ul>
                            <p class="text-xs text-gray-500">An estimate (messages × this month's Utility price): Meta does not split the bill per client. Payment reminders and messages sent by hand are not in this list.</p>
                        @endif
                    </div>
                </div>
            @endif

            @if ($ready)
                <div class="card p-4 space-y-3">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h3 class="font-semibold text-gray-900">Message templates</h3>
                        @if (is_array($templates) && collect($readyTemplates)->keys()->diff(collect($templates)->pluck('name'))->isNotEmpty())
                            <form method="POST" action="{{ route('admin.whatsapp.templates.ready') }}">
                                @csrf
                                <button class="px-4 py-2 rounded-xl bg-brand-600 text-white text-sm font-semibold min-h-[44px]">Add the app's ready templates</button>
                            </form>
                        @endif
                    </div>
                    <p class="text-sm text-gray-600">Needed for the first message to a number and after 24 hours. Made here, Meta reviews them (usually a few minutes).
                        Utility (≈ ₹0.12 each) is for an update the customer expects; with an offer or a link Meta makes it Marketing (≈ ₹0.86).
                        The app uses: {{ collect($readyTemplates)->map(fn ($t, $n) => $t['label'].' ('.$n.')')->implode(', ') }}.</p>
                    @if (is_array($templates))
                        <div class="divide-y border rounded-xl">
                            @forelse ($templates as $t)
                                <div class="p-3 flex items-start justify-between gap-3">
                                    <div class="min-w-0 text-sm">
                                        <div class="font-semibold text-gray-900 break-all">{{ $t['name'] }}
                                            <span class="text-xs font-normal text-gray-500">· {{ ucfirst(strtolower($t['category'])) }} · {{ $t['language'] }}{{ $t['header'] === 'DOCUMENT' ? ' · PDF' : '' }}</span></div>
                                        <div class="text-xs mt-0.5 {{ ['APPROVED' => 'text-green-700', 'REJECTED' => 'text-red-700'][$t['status']] ?? 'text-amber-700' }}">
                                            {{ ['APPROVED' => 'Approved', 'PENDING' => 'In review', 'REJECTED' => 'Rejected', 'PAUSED' => 'Paused', 'DISABLED' => 'Disabled'][$t['status']] ?? $t['status'] }}{{ $t['reason'] ? ': '.str_replace('_', ' ', strtolower($t['reason'])) : '' }}</div>
                                        <div class="text-gray-600 mt-1">{{ $t['body'] }}</div>
                                    </div>
                                    <form method="POST" action="{{ route('admin.whatsapp.templates.destroy') }}" class="shrink-0">
                                        @csrf @method('DELETE')
                                        <input type="hidden" name="name" value="{{ $t['name'] }}">
                                        <button data-confirm="Delete template {{ $t['name'] }}? Meta does not allow the same name again for 30 days." class="px-3 min-h-[40px] rounded-xl border border-gray-200 text-sm text-gray-700">Delete</button>
                                    </form>
                                </div>
                            @empty
                                <div class="p-3 text-sm text-gray-500">No templates yet.</div>
                            @endforelse
                        </div>
                    @endif

                    <details class="border rounded-xl p-3" @if ($errors->has('examples') || old('body')) open @endif>
                        <summary class="text-sm font-semibold text-gray-900 cursor-pointer">New template</summary>
                        <form method="POST" action="{{ route('admin.whatsapp.templates.store') }}" class="space-y-3 mt-3">
                            @csrf
                            <div class="grid sm:grid-cols-3 gap-3">
                                <div>
                                    <x-input-label for="tpl-name" value="Name" />
                                    <x-text-input id="tpl-name" name="name" class="mt-1 w-full" :value="old('name')" placeholder="payment_due" required />
                                </div>
                                <div>
                                    <x-input-label for="tpl-category" value="Category" />
                                    <select id="tpl-category" name="category" class="mt-1 w-full rounded-md border-gray-300 text-sm">
                                        <option value="UTILITY" @selected(old('category') === 'UTILITY')>Utility (update, reminder)</option>
                                        <option value="MARKETING" @selected(old('category') === 'MARKETING')>Marketing (offer, promotion)</option>
                                    </select>
                                </div>
                                <div>
                                    <x-input-label for="tpl-header" value="Attachment" />
                                    <select id="tpl-header" name="header" class="mt-1 w-full rounded-md border-gray-300 text-sm">
                                        <option value="">None</option>
                                        <option value="DOCUMENT" @selected(old('header') === 'DOCUMENT')>PDF</option>
                                    </select>
                                </div>
                            </div>
                            <div>
                                <label for="tpl-body" class="block font-medium text-sm text-gray-700">Message (blanks: @{{1}}, @{{2}}…; not at the very start or end)</label>
                                <textarea id="tpl-body" name="body" rows="3" class="mt-1 w-full rounded-md border-gray-300 text-sm" required>{{ old('body') }}</textarea>
                            </div>
                            <div>
                                <x-input-label for="tpl-examples" value="Sample value for each blank, one per line" />
                                <textarea id="tpl-examples" name="examples" rows="2" class="mt-1 w-full rounded-md border-gray-300 text-sm">{{ old('examples') }}</textarea>
                                <x-input-error :messages="$errors->get('examples')" class="mt-1" />
                            </div>
                            <button class="px-4 py-2 rounded-xl bg-brand-600 text-white text-sm font-semibold min-h-[44px]">Send to Meta for review</button>
                        </form>
                    </details>
                </div>
            @endif

            <div class="card p-4 space-y-2">
                <h3 class="font-semibold text-gray-900">Link the WhatsApp Business app number</h3>
                <p class="text-sm text-gray-700">For a number that is Offline in WhatsApp Manager: Meta opens a window, you type the number and follow Meta's steps
                    in the WhatsApp Business app on the phone (it shows a QR code to scan with that app). The phone and WhatsApp Web keep working.
                    Contacts and the last 6 months of chats are asked for at once.</p>
                @if ($appId && $signupConfig)
                    <form method="POST" action="{{ route('admin.whatsapp.linked') }}" id="wa-link-form">
                        @csrf
                        <input type="hidden" name="code"><input type="hidden" name="waba_id"><input type="hidden" name="phone_id">
                        <button type="button" id="wa-link" class="px-4 py-2 rounded-xl bg-brand-600 text-white text-sm font-semibold min-h-[44px]">Link WhatsApp Business app number</button>
                    </form>
                    <script>
                        (() => {
                            let session = {};
                            window.addEventListener('message', (e) => {
                                if (!/(^|\.)facebook\.com$/.test(new URL(e.origin).hostname)) return;
                                try {
                                    const d = JSON.parse(e.data);
                                    if (d.type === 'WA_EMBEDDED_SIGNUP' && String(d.event || '').startsWith('FINISH')) session = d.data || {};
                                } catch (_) {}
                            });
                            window.fbAsyncInit = () => FB.init({ appId: @json((string) $appId), autoLogAppEvents: true, xfbml: false, version: 'v21.0' });
                            const sdk = document.createElement('script');
                            sdk.src = 'https://connect.facebook.net/en_US/sdk.js'; sdk.async = true; sdk.crossOrigin = 'anonymous';
                            document.head.appendChild(sdk);

                            document.getElementById('wa-link').addEventListener('click', () => {
                                if (!window.FB) return appAlert('Facebook did not load yet. Wait a moment and try again.');
                                FB.login((response) => {
                                    const code = response.authResponse && response.authResponse.code;
                                    if (!code) return appAlert('Not linked: the Meta window was closed before the end.');
                                    let tries = 0; // Meta's "finished" message can come just after the login answer
                                    const send = () => {
                                        if (!session.waba_id && tries++ < 10) return setTimeout(send, 300);
                                        if (!session.waba_id) return appAlert('Meta did not say which account was linked. Try again.');
                                        const form = document.getElementById('wa-link-form');
                                        form.code.value = code; form.waba_id.value = session.waba_id; form.phone_id.value = session.phone_number_id || '';
                                        form.submit();
                                    };
                                    send();
                                }, {
                                    config_id: @json((string) $signupConfig), response_type: 'code', override_default_response_type: true,
                                    extras: { setup: {}, featureType: 'whatsapp_business_app_onboarding', sessionInfoVersion: '3' },
                                });
                            });
                        })();
                    </script>
                @else
                    <p class="text-sm text-amber-700">Needs META_APP_ID and WHATSAPP_SIGNUP_CONFIG_ID in the server .env (Meta app &gt; Facebook Login for Business &gt; Configurations, "WhatsApp Embedded Signup").</p>
                @endif
            </div>

            <div class="card p-4 space-y-2">
                <h3 class="font-semibold text-gray-900">Webhook (Meta app &gt; WhatsApp &gt; Configuration)</h3>
                <p class="text-sm text-gray-700">Callback URL: <code class="bg-gray-100 px-1 rounded break-all">{{ $webhook }}</code></p>
                <p class="text-sm text-gray-700">Verify token: the WHATSAPP_VERIFY_TOKEN from the .env {{ $hasVerifyToken ? '(set)' : '(not set yet)' }}.</p>
                <p class="text-sm text-gray-700">Webhook fields: messages, smb_message_echoes, history, smb_app_state_sync.</p>
            </div>

            @if ($ready)
                <form method="POST" action="{{ route('admin.whatsapp.connect') }}" class="card p-4 space-y-3">
                    @csrf
                    <label class="flex items-start gap-2 text-sm text-gray-700">
                        <input type="checkbox" name="sync" value="1" class="mt-1 rounded border-gray-300">
                        <span>Also bring in the phone's contacts and the last 6 months of chats (Meta allows this only once, within 24 hours of linking the number).</span>
                    </label>
                    <button class="px-4 py-2 rounded-xl bg-brand-600 text-white text-sm font-semibold min-h-[44px]">Connect webhook</button>
                </form>
            @endif

            <p class="text-xs text-gray-500">Who can chat: Admins and anyone with "WhatsApp inbox" (Roles, or Users &gt; Edit). Groups are not synced by WhatsApp.</p>
        </div>
    </div>
</x-app-layout>
