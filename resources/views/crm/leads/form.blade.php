<x-app-layout>
    <x-slot name="header">
        <x-back :href="$lead ? route('crm.leads.show', $lead) : route('crm.leads.index')" :label="$lead ? 'Lead' : 'Leads'" />
        <h2 class="font-bold text-2xl text-gray-900 tracking-tight">{{ $lead ? 'Edit lead' : 'Add lead' }}</h2>
    </x-slot>

    <div class="py-8">
        <div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8">
            @if ($errors->has('phone') && session('existingLead'))
                <div class="mb-4 p-3 rounded bg-amber-50 text-amber-800 text-sm">
                    {{ $errors->first('phone') }} <a href="{{ route('crm.leads.show', session('existingLead')) }}" class="font-semibold underline">Open that lead</a>
                </div>
            @endif

            <form method="POST" action="{{ $lead ? route('crm.leads.update', $lead) : route('crm.leads.store') }}" class="card p-4 sm:p-6 space-y-4">
                @csrf
                @if ($lead) @method('PUT') @endif
                <div class="grid sm:grid-cols-2 gap-4">
                    <div>
                        <x-input-label for="name" value="Name *" />
                        <x-text-input id="name" name="name" class="mt-1 block w-full" :value="old('name', $lead?->name)" required maxlength="100" />
                        <x-input-error :messages="$errors->get('name')" class="mt-1" />
                    </div>
                    <div>
                        <x-input-label for="business" value="Business" />
                        <x-text-input id="business" name="business" class="mt-1 block w-full" :value="old('business', $lead?->business)" maxlength="150" />
                    </div>
                    <div>
                        <x-input-label for="phone" value="Phone / WhatsApp *" />
                        <x-text-input id="phone" name="phone" type="tel" class="mt-1 block w-full" :value="old('phone', $lead?->phone)" required maxlength="30" />
                        <x-input-error :messages="$errors->get('phone')" class="mt-1" />
                    </div>
                    <div>
                        <x-input-label for="alt_phone" value="Other phone" />
                        <x-text-input id="alt_phone" name="alt_phone" type="tel" class="mt-1 block w-full" :value="old('alt_phone', $lead?->alt_phone)" maxlength="30" />
                        <x-input-error :messages="$errors->get('alt_phone')" class="mt-1" />
                    </div>
                    <div>
                        <x-input-label for="email" value="Email" />
                        <x-text-input id="email" name="email" type="email" class="mt-1 block w-full" :value="old('email', $lead?->email)" maxlength="150" />
                        <x-input-error :messages="$errors->get('email')" class="mt-1" />
                    </div>
                    <div>
                        <x-input-label for="city" value="City" />
                        <x-text-input id="city" name="city" class="mt-1 block w-full" :value="old('city', $lead?->city)" maxlength="100" />
                    </div>
                    <div>
                        <x-input-label for="source_detail" value="Where from (referral, call, event…)" />
                        <x-text-input id="source_detail" name="source_detail" class="mt-1 block w-full" :value="old('source_detail', $lead?->source_detail)" maxlength="150" />
                    </div>
                    <div>
                        <x-input-label for="expected_value" value="Expected value (₹ / month)" />
                        <x-text-input id="expected_value" name="expected_value" type="number" min="0" step="1" class="mt-1 block w-full" :value="old('expected_value', $lead?->expected_value ? (int) $lead->expected_value : null)" />
                        <x-input-error :messages="$errors->get('expected_value')" class="mt-1" />
                    </div>
                </div>

                <fieldset>
                    <legend class="block font-medium text-sm text-gray-700">Needs</legend>
                    <div class="mt-2 flex flex-wrap gap-2">
                        @foreach (array_unique(array_merge(App\Models\Lead::NEEDS, $lead?->needs ?? [])) as $need)
                            <label class="px-3 py-1.5 rounded-full border border-gray-200 text-sm inline-flex items-center gap-2 bg-white">
                                <input type="checkbox" name="needs[]" value="{{ $need }}" @checked(in_array($need, old('needs', $lead?->needs ?? []))) class="rounded text-brand-600"> {{ $need }}
                            </label>
                        @endforeach
                    </div>
                </fieldset>

                <div>
                    <x-input-label for="notes" value="Notes" />
                    <textarea id="notes" name="notes" rows="3" maxlength="2000" class="mt-1 block w-full border-gray-300 rounded-xl shadow-sm text-sm">{{ old('notes', $lead?->notes) }}</textarea>
                </div>

                @if (! $lead && $people->isNotEmpty())
                    <div>
                        <x-input-label for="assigned_to" value="Give to" />
                        <select id="assigned_to" name="assigned_to" class="mt-1 block w-full border-gray-300 rounded-xl shadow-sm text-sm min-h-[44px]">
                            <option value="">Auto (Sales Executive with the fewest open leads)</option>
                            @foreach ($people as $person)
                                <option value="{{ $person->id }}" @selected(old('assigned_to') == $person->id)>{{ $person->name }} · {{ $person->role->label() }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif

                <div class="flex gap-2">
                    <button class="px-5 min-h-[44px] rounded-xl bg-brand-600 text-white text-sm font-semibold">Save lead</button>
                    <a href="{{ $lead ? route('crm.leads.show', $lead) : route('crm.leads.index') }}" class="px-5 min-h-[44px] rounded-xl border border-gray-300 text-sm font-semibold text-gray-700 inline-flex items-center">Cancel</a>
                </div>
            </form>
        </div>
    </div>
</x-app-layout>
