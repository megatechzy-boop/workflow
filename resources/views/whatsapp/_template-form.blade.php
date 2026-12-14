{{--
    Approved template (+ PDF / photo when the template has one): first message, or after the 24-hour window.
    Each blank has a plain name and an example (WhatsAppTemplates::guide), and the message is shown as it will be sent.
--}}
@if (! $templates)
    <p class="text-sm text-gray-500">No approved templates yet. Make one in Settings &gt; WhatsApp and wait for Meta's approval.</p>
@else
    @php
        $list = collect($templates)->map(fn ($t) => $t + App\Support\WhatsAppTemplates::guide($t))->sortBy('label')->values();
        $name = $withNumber ? '' : (string) $chat->name;
    @endphp
    <form method="POST" action="{{ $action }}" enctype="multipart/form-data" class="space-y-3"
        x-data="waTemplate(@js($list), @js(old('template', '')), @js(array_values((array) old('params', []))), @js($name))">
        @csrf
        @if ($withNumber)
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                <input name="number" value="{{ old('number') }}" required inputmode="tel" placeholder="Number, e.g. 98908 40101" aria-label="Number"
                    class="border-gray-300 rounded-xl shadow-sm text-sm min-h-[44px]">
                <input name="name" value="{{ old('name') }}" placeholder="Name (optional)" aria-label="Name" maxlength="80"
                    class="border-gray-300 rounded-xl shadow-sm text-sm min-h-[44px]">
            </div>
        @endif
        <select name="template" x-model="key" @change="reset()" required aria-label="Message" class="block w-full border-gray-300 rounded-xl shadow-sm text-sm min-h-[44px]">
            <option value="">Pick a message</option>
            @foreach ($list as $t)
                <option value="{{ $t['key'] }}">{{ $t['label'] }}</option>
            @endforeach
        </select>
        <template x-if="current">
            <div class="space-y-3">
                <p class="text-sm text-gray-600" x-show="current.when" x-text="current.when"></p>
                <template x-for="(field, i) in current.fields" :key="current.key + i">
                    <label class="block text-sm font-medium text-gray-700">
                        <span x-text="field.label"></span>
                        <input :name="'params[' + i + ']'" x-model="values[i]" required maxlength="500" :placeholder="field.example ? 'e.g. ' + field.example : ''"
                            class="mt-1 block w-full border-gray-300 rounded-xl shadow-sm text-sm font-normal min-h-[44px]">
                    </label>
                </template>
                <template x-if="current.header === 'DOCUMENT' || current.header === 'IMAGE'">
                    <label class="block text-sm font-medium text-gray-700">
                        <span x-text="current.header === 'DOCUMENT' ? 'PDF to send' : 'Photo to send'"></span>
                        <input type="file" name="file" required :accept="current.header === 'DOCUMENT' ? '.pdf' : 'image/*'" class="block w-full text-sm font-normal mt-1">
                    </label>
                </template>
                <div>
                    <div class="text-xs font-semibold text-gray-500 mb-1">The client will see</div>
                    <p class="text-sm text-gray-800 whitespace-pre-line break-words bg-gray-50 rounded-xl p-3"><template x-for="(part, i) in preview" :key="i"><span
                        x-text="part.text" :class="part.blank ? 'text-amber-700 font-semibold' : ''"></span></template></p>
                </div>
                <p class="text-xs text-gray-500" x-show="current.category === 'MARKETING'">Marketing message: Meta charges about ₹0.86 + GST. Others cost about ₹0.12.</p>
            </div>
        </template>
        <button class="px-4 py-2 rounded-xl bg-brand-600 text-white text-sm font-semibold min-h-[44px]" onclick="if (this.form.checkValidity()) this.textContent = 'Sending…'">Send message</button>
    </form>
    <script>
        function waTemplate(list, key, values, name) {
            return {
                list, key, values,
                init() { if (this.current && ! this.values.length) this.reset(); },
                get current() { return this.list.find((t) => t.key === this.key); },
                reset() { this.values = (this.current?.fields ?? []).map((f) => (f.name ? name : '')); },
                // the message cut at its blanks: what is typed, or the field's name while it is empty
                get preview() {
                    return (this.current?.body ?? '').split(/(\{\{\d+\}\})/).filter(Boolean).map((text) => {
                        const n = text.match(/^\{\{(\d+)\}\}$/)?.[1];
                        if (! n) return { text };
                        const value = (this.values[n - 1] ?? '').trim();
                        return value ? { text: value } : { text: '[' + (this.current.fields[n - 1]?.label ?? '') + ']', blank: true };
                    });
                },
            };
        }
    </script>
@endif
