{{-- ₹499 Instagram audit: opened from www.megatechzy.com/audit (customers read Hinglish there, so here too) --}}
@php($price = config('business.audit.price'))
<x-public-layout title="Instagram Audit, ₹{{ $price }}">
    <form method="POST" action="{{ route('audit.submit') }}" class="card p-6 space-y-5" x-data="{ busy: false }" @submit="busy = true" @pageshow.window="busy = false">
        @csrf
        <input type="hidden" name="ad" value="{{ old('ad', $ad) }}">
        <input type="text" name="website" tabindex="-1" autocomplete="off" class="hidden" aria-hidden="true">
        <p class="text-sm text-gray-600">Step 1 of 2: yeh details bharo. Agle page par ₹{{ $price }} ka payment hoga.</p>

        <div>
            <x-input-label for="name" value="Aapka naam" />
            <x-text-input id="name" name="name" class="mt-1 block w-full" :value="old('name')" autocomplete="name" maxlength="100" required />
            <x-input-error :messages="$errors->get('name')" class="mt-2" />
        </div>
        <div>
            <x-input-label for="phone" value="WhatsApp number" />
            <x-text-input id="phone" name="phone" type="tel" class="mt-1 block w-full" :value="old('phone')" placeholder="98765 43210" autocomplete="tel" required />
            <p class="text-xs text-gray-500 mt-1">Audit ki PDF isi number par aayegi.</p>
            <x-input-error :messages="$errors->get('phone')" class="mt-2" />
        </div>
        <div>
            <x-input-label for="instagram" value="Instagram ID" />
            <x-text-input id="instagram" name="instagram" class="mt-1 block w-full" :value="old('instagram')" placeholder="mera_salon" autocapitalize="none" autocorrect="off" spellcheck="false" required />
            <p class="text-xs text-gray-500 mt-1">Profile public rakho. Password kabhi mat dena, hum maangte bhi nahi.</p>
            <x-input-error :messages="$errors->get('instagram')" class="mt-2" />
        </div>

        @foreach ([['business_type', 'Business type', App\Models\AuditOrder::BUSINESS_TYPES], ['budget', 'Har mahine marketing ka budget', App\Models\AuditOrder::BUDGETS],
            ['timeline', 'Marketing kab shuru karni hai?', App\Models\AuditOrder::TIMELINES]] as [$field, $label, $options])
            <div>
                <x-input-label :for="$field" :value="$label" />
                <select id="{{ $field }}" name="{{ $field }}" required class="mt-1 block w-full border-gray-300 rounded-xl shadow-sm min-h-[44px]">
                    <option value="">Chuno</option>
                    @foreach ($options as $option)<option value="{{ $option }}" @selected(old($field) === $option)>{{ $option }}</option>@endforeach
                </select>
                <x-input-error :messages="$errors->get($field)" class="mt-2" />
            </div>
        @endforeach

        <div>
            <label class="flex items-start gap-3 text-sm text-gray-700">
                <input type="checkbox" name="consent" value="1" required @checked(old('consent')) class="mt-0.5 h-5 w-5 shrink-0 rounded border-gray-300 text-brand-600">
                <span>Main sehmat hoon ki Mega Techzy meri details audit banane aur WhatsApp / call par baat karne ke liye use kare.
                    <a href="{{ App\Models\Lead::PRIVACY_URL }}" target="_blank" rel="noopener" class="text-brand-700 underline">Privacy Policy</a></span>
            </label>
            <x-input-error :messages="$errors->get('consent')" class="mt-2" />
        </div>

        @if (config('services.turnstile.site_key') && config('services.turnstile.secret_key'))
            <div class="cf-turnstile" data-sitekey="{{ config('services.turnstile.site_key') }}" data-appearance="interaction-only" data-size="flexible"></div>
            <script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
        @endif
        <x-input-error :messages="$errors->get('turnstile')" class="mt-2" />

        <button :disabled="busy" class="w-full min-h-[48px] rounded-xl bg-brand-600 text-white font-semibold disabled:opacity-60">Payment par jao</button>
        <p class="text-xs text-gray-500 text-center">PDF 48 ghante mein WhatsApp par. Time par na mile to poora ₹{{ $price }} wapas.</p>
    </form>
</x-public-layout>
