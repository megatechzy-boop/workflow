@props(['files', 'type' => null, 'rows' => null, 'sort' => 'newest', 'sorts' => []])
{{-- Tick several files of this page (tiles carry x-select-tick). $files: id => [size (0 = not known), del, pin]; $rows: posts to put them under --}}
@php($rows ??= collect())
<div x-data="{
        on: false, ids: [], busy: false,
        view: $el.dataset.view,
        show(view) { this.view = this.$root.dataset.view = view; try { localStorage.filesView = view } catch (e) {} },
        files: @js((object) $files->all()),
        count(what) { return this.ids.filter((id) => this.files[id]?.[what]).length },
        get bytes() { return this.ids.reduce((sum, id) => sum + (this.files[id]?.size || 0), 0) },
        get size() { return this.bytes >= 1048576 ? (this.bytes / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(this.bytes / 1024)) + ' KB' },
        get all() { return this.ids.length === Object.keys(this.files).length },
        stop() { this.on = false; this.ids = [] },
        get deleteQuestion() {
            const n = this.count('del'), left = this.ids.length - n;
            return `Delete ${n} ${n === 1 ? 'file' : 'files'}? This cannot be undone.` + (left ? ` ${left} uploaded by others will stay.` : '');
        },
    }" @keydown.escape.window="on && stop()" class="space-y-4" :class="on && 'pb-40'" data-view="medium">
    {{-- Large / Medium / List, kept per browser; set before the files are drawn, so nothing jumps (look: .files-grid in app.css) --}}
    <script>try { if (['large', 'list'].includes(localStorage.filesView)) document.currentScript.parentElement.dataset.view = localStorage.filesView } catch (e) {}</script>
    @if ($files->count() > 1)
        <div class="flex flex-wrap items-center justify-end gap-2">
            <form method="GET" class="mr-auto">
                @foreach (request()->only(['client', 'folder', 'kind', 'item', 'month']) as $key => $value)
                    @if (is_string($value))<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endif
                @endforeach
                <select name="sort" onchange="this.form.submit()" aria-label="Sort files" class="border-gray-300 rounded-xl shadow-sm text-sm min-h-[44px]">
                    @foreach ($sorts as $key => $label)
                        <option value="{{ $key }}" @selected($sort === $key)>{{ $label }}</option>
                    @endforeach
                </select>
            </form>
            <div class="flex p-1 gap-1 rounded-xl bg-gray-100" role="radiogroup" aria-label="View">
                @foreach (['large' => ['Large', 'photo'], 'medium' => ['Medium', 'grid'], 'list' => ['List', 'menu']] as $key => [$label, $icon])
                    <button type="button" role="radio" title="{{ $label }}" aria-label="{{ $label }}" @click="show('{{ $key }}')" :aria-checked="view === '{{ $key }}'"
                        :class="view === '{{ $key }}' ? 'bg-white shadow-sm text-brand-600' : 'text-gray-500'" class="w-10 h-9 inline-flex items-center justify-center rounded-lg"><x-icon :name="$icon" class="w-5 h-5" /></button>
                @endforeach
            </div>
            <button type="button" @click="on ? stop() : on = true" class="px-4 min-h-[44px] inline-flex items-center gap-2 rounded-xl border border-gray-300 bg-white text-sm font-semibold text-gray-700 hover:bg-gray-50">
                <x-icon name="tick" class="w-4 h-4" x-show="! on" /> <span x-text="on ? 'Cancel' : 'Select'">Select</span>
            </button>
        </div>
    @endif

    {{ $slot }}

    {{-- Above the phone's tab bar; next to the sidebar on a laptop --}}
    <div x-show="on" x-cloak role="region" aria-label="Selected files"
        class="fixed z-30 inset-x-0 lg:left-64 bottom-[calc(4.5rem+env(safe-area-inset-bottom))] lg:bottom-6 px-3 sm:px-6 lg:px-8 pointer-events-none">
        <div class="card pointer-events-auto max-w-3xl mx-auto p-3 shadow-2xl space-y-2">
            <div class="flex items-center justify-between gap-3 text-sm">
                <span class="font-semibold text-gray-900" aria-live="polite" x-text="ids.length ? `${ids.length} selected` + (bytes ? ` · ${size}` : '') : 'Tap the files to select'"></span>
                <span class="flex items-center gap-2">
                    <button type="button" class="px-2 min-h-[36px] text-brand-600 font-semibold" @click="ids = all ? [] : Object.keys(files)" x-text="all ? 'Clear' : 'Select all'" title="All files on this page"></button>
                    <button type="button" class="px-2 min-h-[36px] text-gray-600 font-semibold" @click="stop()">Cancel</button>
                </span>
            </div>
            <div class="flex flex-wrap items-center gap-2" x-show="ids.length">
                <form method="GET" action="{{ route('assets.zip') }}"
                    @submit="if (ids.length > 1 && bytes > {{ \App\Models\Asset::ZIP_MB }} * 1048576) { $event.preventDefault(); appAlert('Together these files are more than {{ \App\Models\Asset::ZIP_MB }} MB. Tick fewer files, or download the big videos one by one.'); return } busy = true; setTimeout(() => busy = false, 6000)">
                    @if ($type)<input type="hidden" name="type" value="{{ $type }}">@endif
                    <template x-for="id in ids" :key="id"><input type="hidden" name="ids[]" :value="id"></template>
                    <button :disabled="busy" class="px-4 min-h-[44px] inline-flex items-center gap-2 rounded-xl bg-brand-600 text-white text-sm font-semibold disabled:opacity-60">
                        <x-icon name="download" class="w-4 h-4" /> <span x-text="busy ? 'Preparing…' : 'Download'">Download</span>
                    </button>
                </form>
                @unless ($type)
                    <form method="POST" action="{{ route('assets.bulk') }}" class="contents">
                        @csrf
                        <template x-for="id in ids" :key="id"><input type="hidden" name="ids[]" :value="id"></template>
                        <button name="action" value="pin" x-show="count('pin')" class="px-4 min-h-[44px] inline-flex items-center gap-2 rounded-xl border border-gray-300 text-sm font-semibold text-gray-700 hover:bg-gray-50" title="Keep these files for good">
                            <x-icon name="pin" class="w-4 h-4" /> <span x-text="`Pin ${count('pin')}`"></span>
                        </button>
                        <button name="action" value="delete" x-show="count('del')" :data-confirm="deleteQuestion" class="px-4 min-h-[44px] rounded-xl border border-red-200 text-sm font-semibold text-red-600 hover:bg-red-50"><span x-text="`Delete ${count('del')}`"></span></button>
                    </form>
                    @if ($rows->isNotEmpty())
                        <form method="POST" action="{{ route('assets.bulk') }}" class="flex flex-1 min-w-[14rem] gap-2">
                            @csrf
                            <template x-for="id in ids" :key="id"><input type="hidden" name="ids[]" :value="id"></template>
                            <select name="calendar_item_id" required aria-label="Post for the selected files" class="min-w-0 flex-1 min-h-[44px] border-gray-300 rounded-xl text-sm">
                                <option value="">Add to a post…</option>
                                @foreach ($rows as $row)
                                    <option value="{{ $row->id }}">{{ $row->post_date?->format('d M') }} · {{ $row->typeLabel() }}{{ $row->creative_copy ? ' · '.\Illuminate\Support\Str::limit($row->creative_copy, 25) : '' }}</option>
                                @endforeach
                            </select>
                            <button name="action" value="link" class="px-4 min-h-[44px] rounded-xl border border-gray-300 text-sm font-semibold text-gray-700 hover:bg-gray-50">Add</button>
                        </form>
                    @endif
                @endunless
            </div>
        </div>
    </div>
</div>
