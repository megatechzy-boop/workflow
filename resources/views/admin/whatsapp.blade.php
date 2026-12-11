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
