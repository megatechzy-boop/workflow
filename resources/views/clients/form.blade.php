<x-app-layout>
    <x-slot name="header">
        <x-back :href="route('clients.index')" label="Clients" />
        <h2 class="font-bold text-2xl text-gray-900 tracking-tight">
            {{ $client->exists ? 'Edit Client: '.$client->name : 'New Client' }}
        </h2>
    </x-slot>

    <div class="py-8">
        <div class="max-w-2xl mx-auto sm:px-6 lg:px-8 space-y-4">
            @if (session('status'))
                <div class="p-3 rounded bg-green-50 text-green-800 text-sm">{{ session('status') }}</div>
            @endif

            @if ($client->exists)
                {{-- Onboarding: private link for the client; answers become the team's brief --}}
                <div class="card p-5 space-y-3">
                    <div class="flex items-center justify-between gap-3">
                        <div class="font-semibold">Onboarding form</div>
                        @if ($client->onboarded_at)
                            <a href="{{ route('clients.brief', $client) }}" class="text-sm text-brand-600 hover:underline">View brief (filled {{ $client->onboarded_at->format('d M') }})</a>
                        @else
                            <span class="text-sm text-gray-500">Not filled yet</span>
                        @endif
                    </div>
                    @if ($client->onboarding_token)
                        @php($link = route('onboarding.form', $client->onboarding_token))
                        <div class="text-sm break-all text-gray-600">{{ $link }}</div>
                        <div class="flex flex-wrap gap-2" x-data>
                            <button type="button" @click="navigator.clipboard.writeText(@js($link)); $el.textContent = 'Copied'" class="px-3 py-2 rounded-xl border border-gray-300 text-sm font-semibold text-gray-700">Copy link</button>
                            <a href="https://wa.me/?text={{ rawurlencode("Hi! Please fill this onboarding form so we can get started: $link") }}" target="_blank" rel="noopener" class="px-3 py-2 rounded-xl bg-green-50 text-green-800 text-sm font-semibold">Send on WhatsApp</a>
                        </div>
                    @else
                        <form method="POST" action="{{ route('clients.onboardingLink', $client) }}">
                            @csrf
                            <button class="px-4 py-2 rounded-xl bg-brand-600 text-white text-sm font-semibold">Create onboarding link</button>
                        </form>
                    @endif
                </div>
            @endif

            <div class="card p-6">
                <form method="POST" action="{{ $client->exists ? route('clients.update', $client) : route('clients.store') }}" class="space-y-5">
                    @csrf
                    @if ($client->exists) @method('PUT') @endif

                    <div>
                        <x-input-label for="name" value="Client / Brand Name" />
                        <x-text-input id="name" name="name" class="mt-1 block w-full" :value="old('name', $client->name)" required autofocus />
                        <x-input-error :messages="$errors->get('name')" class="mt-2" />
                    </div>

                    <div>
                        <x-input-label for="contact_email" value="Contact Email" />
                        <x-text-input id="contact_email" name="contact_email" type="email" class="mt-1 block w-full" :value="old('contact_email', $client->contact_email)" />
                        <x-input-error :messages="$errors->get('contact_email')" class="mt-2" />
                    </div>

                    <div>
                        <x-input-label for="phone" value="Phone" />
                        <x-text-input id="phone" name="phone" class="mt-1 block w-full" :value="old('phone', $client->phone)" />
                        <x-input-error :messages="$errors->get('phone')" class="mt-2" />
                    </div>

                    <div>
                        <x-input-label for="address" value="Billing address (shown on invoices)" />
                        <textarea id="address" name="address" rows="3" class="mt-1 block w-full border-gray-300 rounded-xl shadow-sm focus:border-brand-500 focus:ring-brand-500">{{ old('address', $client->address) }}</textarea>
                        <x-input-error :messages="$errors->get('address')" class="mt-2" />
                    </div>

                    <div class="grid sm:grid-cols-2 gap-4">
                        <div>
                            <x-input-label for="package_id" value="Package" />
                            <select id="package_id" name="package_id" class="mt-1 block w-full border-gray-300 rounded-xl shadow-sm focus:border-brand-500 focus:ring-brand-500">
                                <option value="">No package</option>
                                @foreach ($packages as $package)
                                    <option value="{{ $package->id }}" @selected(old('package_id', $client->package_id) == $package->id)>
                                        {{ $package->name }}@if (auth()->user()->hasPermission(App\Enums\Permission::ViewPrices)) · {{ $package->priceLabel() }}@endif
                                    </option>
                                @endforeach
                            </select>
                            <x-input-error :messages="$errors->get('package_id')" class="mt-2" />
                        </div>
                        <div>
                            <x-input-label for="package_start" value="Package start date" />
                            <x-text-input id="package_start" name="package_start" type="date" class="mt-1 block w-full" :value="old('package_start', $client->package_start?->format('Y-m-d'))" />
                            <x-input-error :messages="$errors->get('package_start')" class="mt-2" />
                        </div>
                    </div>

                    @if (auth()->user()->isAdmin())
                        @php($priceType = old('price_type', $client->custom_price !== null ? 'custom' : 'package'))
                        <fieldset x-data="{ type: @js($priceType) }">
                            <legend class="text-sm font-medium text-gray-700">Monthly price</legend>
                            <div class="mt-1 flex flex-wrap gap-4">
                                @foreach (['package' => 'Package price', 'custom' => 'Custom price'] as $key => $label)
                                    <label class="min-h-[44px] inline-flex items-center gap-2 text-sm text-gray-700">
                                        <input type="radio" name="price_type" value="{{ $key }}" x-model="type" @checked($priceType === $key) class="border-gray-300 text-brand-600 focus:ring-brand-500"> {{ $label }}
                                    </label>
                                @endforeach
                            </div>
                            <div x-show="type === 'custom'" @if ($priceType !== 'custom') x-cloak @endif>
                                <x-input-label for="custom_price" value="Custom price per month (₹)" />
                                <x-text-input id="custom_price" name="custom_price" type="number" min="1" inputmode="numeric" class="mt-1 block w-full sm:w-64" :value="old('custom_price', $client->custom_price)" x-bind:disabled="type !== 'custom'" />
                                <p class="mt-1 text-xs text-gray-500">Only for this client. It stays the same when the package price changes. Bills already sent do not change.</p>
                            </div>
                            <x-input-error :messages="$errors->get('custom_price')" class="mt-2" />
                        </fieldset>
                    @endif

                    @if ($metaPages->isNotEmpty())
                        <div>
                            <x-input-label for="meta_page_id" value="Facebook Page (approved posts publish here and on its Instagram)" />
                            <select id="meta_page_id" name="meta_page_id" class="mt-1 block w-full border-gray-300 rounded-xl shadow-sm">
                                <option value="">Not linked</option>
                                @foreach ($metaPages as $metaPage)
                                    <option value="{{ $metaPage->id }}" @selected(old('meta_page_id', $client->meta_page_id) == $metaPage->id)>{{ $metaPage->label() }}</option>
                                @endforeach
                            </select>
                            <x-input-error :messages="$errors->get('meta_page_id')" class="mt-2" />
                        </div>
                    @endif

                    @if ($adAccounts->isNotEmpty())
                        <div>
                            <x-input-label for="meta_ad_account_id" value="Ad account (boosts are charged here: the client's own account)" />
                            <select id="meta_ad_account_id" name="meta_ad_account_id" class="mt-1 block w-full border-gray-300 rounded-xl shadow-sm">
                                <option value="">Not linked</option>
                                @foreach ($adAccounts as $adAccount)
                                    <option value="{{ $adAccount->id }}" @selected(old('meta_ad_account_id', $client->meta_ad_account_id) == $adAccount->id)>{{ $adAccount->label() }}</option>
                                @endforeach
                            </select>
                            <x-input-error :messages="$errors->get('meta_ad_account_id')" class="mt-2" />
                        </div>
                    @endif

                    <div>
                        <x-input-label for="notes" value="Notes" />
                        <textarea id="notes" name="notes" rows="4" class="mt-1 block w-full border-gray-300 rounded-xl shadow-sm focus:border-brand-500 focus:ring-brand-500">{{ old('notes', $client->notes) }}</textarea>
                        <x-input-error :messages="$errors->get('notes')" class="mt-2" />
                    </div>

                    <label class="flex items-center gap-2">
                        <input type="checkbox" name="is_active" value="1" class="rounded border-gray-300" @checked(old('is_active', $client->is_active))>
                        <span class="text-sm text-gray-700">Active</span>
                    </label>

                    <label class="flex items-center gap-2">
                        <input type="checkbox" name="is_internal" value="1" class="rounded border-gray-300" @checked(old('is_internal', $client->is_internal))>
                        <span class="text-sm text-gray-700">Internal brand (our own, e.g. Mega Techzy): no Customer approval step</span>
                    </label>

                    <fieldset>
                        <legend class="block font-medium text-sm text-gray-700">Caption languages (Generate with AI: pick one per post)</legend>
                        @php($ticked = old('caption_languages', $client->caption_languages ?? ['en']))
                        <div class="mt-1 flex flex-wrap gap-x-4 gap-y-2">
                            @foreach (\App\Support\ReviewTemplates::LANGUAGES as $key => $label)
                                <label class="flex items-center gap-2 text-sm text-gray-700 min-h-[32px]">
                                    <input type="checkbox" name="caption_languages[]" value="{{ $key }}" class="rounded border-gray-300" @checked(in_array($key, $ticked, true))> {{ $label }}
                                </label>
                            @endforeach
                        </div>
                    </fieldset>
                    <div>
                        <x-input-label for="caption_style" value="Caption style (Generate with AI)" />
                        <textarea id="caption_style" name="caption_style" rows="5" maxlength="3000" class="mt-1 block w-full border-gray-300 rounded-xl shadow-sm text-sm"
                            placeholder="Tone: friendly. 3-4 lines. Max 1 emoji. End every caption with: Call 98xxxxxxxx. Always add #brandname. Never use the word 'cheap'.&#10;Sample caption: ...">{{ old('caption_style', $client->caption_style) }}</textarea>
                        <p class="text-xs text-gray-500 mt-1">The AI follows these rules over its defaults. Empty = default style (2-4 lines, call to action, max 2 emojis, 5-10 hashtags).</p>
                        <x-input-error :messages="$errors->get('caption_style')" class="mt-1" />
                    </div>

                    <fieldset class="space-y-3 border-t pt-4">
                        <legend class="text-sm font-semibold text-gray-900">Google reviews</legend>
                        <label class="flex items-center gap-2">
                            <input type="checkbox" name="gbp_auto_reply" value="1" class="rounded border-gray-300" @checked(old('gbp_auto_reply', $client->gbp_auto_reply))>
                            <span class="text-sm text-gray-700">Auto reply to 4–5 star reviews (from templates, 10–30 min later)</span>
                        </label>
                        <fieldset>
                            <legend class="block font-medium text-sm text-gray-700">Reply languages</legend>
                            @php($ticked = old('gbp_languages', $client->gbp_languages ?? ['en']))
                            <div class="mt-1 flex flex-wrap gap-x-4 gap-y-2">
                                @foreach (\App\Support\ReviewTemplates::LANGUAGES as $key => $label)
                                    <label class="flex items-center gap-2 text-sm text-gray-700 min-h-[32px]">
                                        <input type="checkbox" name="gbp_languages[]" value="{{ $key }}" class="rounded border-gray-300" @checked(in_array($key, $ticked, true))> {{ $label }}
                                    </label>
                                @endforeach
                            </div>
                            <p class="text-xs text-gray-500 mt-1">Several ticked: the reply goes in the review's own language (Devanagari → Marathi / Hindi, English letters → English, then Hinglish / Marathi in English letters). Can't tell (stars only) → the first ticked in this list.</p>
                        </fieldset>
                        <label class="flex items-center gap-2">
                            <input type="checkbox" name="is_healthcare" value="1" class="rounded border-gray-300" @checked(old('is_healthcare', $client->is_healthcare))>
                            <span class="text-sm text-gray-700">Healthcare (doctor, clinic, hospital): replies never use the reviewer's name</span>
                        </label>
                    </fieldset>

                    <div class="flex items-center gap-3">
                        <x-primary-button>{{ $client->exists ? 'Update' : 'Create' }}</x-primary-button>
                        <a href="{{ route('clients.index') }}" class="text-sm text-gray-600 hover:underline">Cancel</a>
                    </div>
                </form>
            </div>
        </div>
    </div>
</x-app-layout>
