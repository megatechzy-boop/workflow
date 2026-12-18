{{-- Team inbox like WhatsApp Web: chat list | chat | who it is. Phone: the list, then the chat full screen. $chat = the open chat or null --}}
@php($keep = array_filter(['q' => $filters['q'] ?? null, 'show' => $filters['show'] ?? null]))
@php($newFailed = $errors->any() && old('number') !== null)
@php($templateFailed = $errors->any() && ! $newFailed && old('template') !== null)
<x-app-layout>
    <div class="py-4">
        <div class="sm:px-6 lg:px-8" x-data="{ newOpen: @js($newFailed), template: @js($templateFailed), info: false, docs: false, photo: null }"
            @keydown.escape.window="newOpen = template = info = docs = false; photo = null">
            @if (! $ready)
                <div class="p-3 mb-3 rounded bg-amber-50 text-amber-800 text-sm">WhatsApp is not connected yet (Settings &gt; WhatsApp).</div>
            @endif
            <div class="md:card md:flex md:overflow-hidden md:h-[calc(100dvh-12rem)] lg:h-[calc(100dvh-7.5rem)] md:min-h-[26rem]">
                {{-- Chats --}}
                <section class="{{ $chat ? 'hidden md:flex' : 'flex card overflow-hidden md:rounded-none md:border-0 md:shadow-none' }} flex-col md:w-72 lg:w-80 shrink-0 min-h-0"
                    x-data="waList(@js(route('whatsapp.index', $keep + ['list' => 1, 'active' => $chat?->id ?? 0, 'page' => $chats->currentPage()])))" aria-label="Chats">
                    <div class="p-3 space-y-3 border-b border-gray-100">
                        <div class="flex items-center justify-between gap-2">
                            <h2 class="font-bold text-2xl text-gray-900 tracking-tight">WhatsApp</h2>
                            @if ($ready)
                                <button type="button" @click="newOpen = true" class="inline-flex items-center gap-2 px-3 min-h-[40px] rounded-xl bg-brand-600 text-white text-sm font-semibold"><x-icon name="send" class="w-4 h-4" /> New</button>
                            @endif
                        </div>
                        <form method="GET" action="{{ route('whatsapp.index') }}" role="search">
                            <input type="search" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="Search name, number or message" aria-label="Search" maxlength="60"
                                class="w-full border-gray-300 rounded-full shadow-sm px-4 min-h-[40px] text-base md:text-sm">
                            @if ($filters['show'] ?? null)
                                <input type="hidden" name="show" value="{{ $filters['show'] }}">
                            @endif
                        </form>
                        <nav class="flex flex-wrap gap-2 text-sm" aria-label="Show">
                            @foreach (['' => 'All', 'reply' => 'Needs reply', 'unread' => 'Unread', 'open' => '24h open', 'mine' => 'Mine'] as $key => $label)
                                @continue($key === 'mine' && ! $counts['mine'] && ($filters['show'] ?? '') !== 'mine')
                                @php($on = ($filters['show'] ?? '') === $key)
                                <a href="{{ route('whatsapp.index', array_filter(['q' => $filters['q'] ?? null, 'show' => $key ?: null])) }}" @if ($on) aria-current="true" @endif
                                    class="px-3 min-h-[36px] flex items-center gap-1 rounded-full border font-medium {{ $on ? 'border-brand-600 bg-brand-50 text-brand-700' : 'border-gray-200 text-gray-700 hover:bg-gray-50' }}">{{ $label }}
                                    @if ($key)
                                        <span x-text="counts.{{ $key }}" x-show="counts.{{ $key }}">{{ $counts[$key] ?: '' }}</span>
                                    @endif
                                </a>
                            @endforeach
                        </nav>
                    </div>
                    @if (! $chat && session('status'))
                        <div class="p-3 bg-green-50 text-green-800 text-sm">{{ session('status') }}</div>
                    @endif
                    <div x-ref="rows" class="flex-1 min-h-0 md:overflow-y-auto">
                        @include('whatsapp._list', ['active' => $chat?->id])
                    </div>
                </section>

                @if (! $chat)
                    <div class="hidden md:flex flex-1 flex-col items-center justify-center gap-2 bg-gray-50 border-l border-gray-200 text-center p-6">
                        <x-icon name="chat" class="w-12 h-12 text-gray-300" />
                        <p class="font-semibold text-gray-900">Pick a chat</p>
                        <p class="text-sm text-gray-500">Choose a chat on the left, or start one with "New".</p>
                    </div>
                @else
                    @php($window = $chat->windowEndsAt())
                    <section class="fixed inset-0 z-40 md:relative md:inset-auto md:z-0 flex flex-col flex-1 min-w-0 min-h-0 bg-white md:border-l border-gray-200" aria-label="Chat"
                        x-data="waChat(@js(route('whatsapp.poll', $found ? [$chat, 'm' => $found] : $chat)), @js($window?->toIso8601String()), @js($chat->waitingFor()), @js($found), @js($replies))">
                        <div class="pt-safe border-b border-gray-200">
                            <div class="flex items-center gap-2 px-3 py-2">
                                <a href="{{ route('whatsapp.index', $keep) }}" class="md:hidden -ml-2 rounded-full text-gray-600 hover:bg-gray-100 min-h-[44px] min-w-[44px] flex items-center justify-center" aria-label="Back to chats"><x-icon name="arrow-left" class="w-5 h-5" /></a>
                                <span class="w-10 h-10 rounded-full bg-brand-100 text-brand-700 flex items-center justify-center font-semibold shrink-0">{{ mb_strtoupper(mb_substr($chat->name ?: '#', 0, 1)) }}</span>
                                <div class="flex-1 min-w-0">
                                    <h3 class="font-semibold text-gray-900 truncate">{{ $chat->title() }}</h3>
                                    <p class="text-xs text-gray-500 truncate">{{ ($who['client'] ?? null) ? 'Client · ' : (($who['lead'] ?? null) ? 'Lead · ' : '') }}+{{ $chat->wa_id }}</p>
                                </div>
                                <button type="button" @click="info = ! info" class="xl:hidden px-3 min-h-[44px] rounded-xl text-sm font-semibold text-brand-700 hover:bg-gray-100" :aria-expanded="info">Details</button>
                            </div>
                        </div>

                        @if (session('status'))
                            <div class="px-4 py-2 bg-green-50 text-green-800 text-sm">{{ session('status') }}</div>
                        @endif
                        @if ($errors->any() && ! $newFailed && ! $templateFailed)
                            <div class="px-4 py-2 bg-red-50 text-red-700 text-sm">{{ $errors->first() }}</div>
                        @endif

                        <div x-show="waiting" @if (! $chat->waiting_since) style="display: none" @endif class="border-b border-gray-200 bg-amber-50">
                            <form method="POST" action="{{ route('whatsapp.done', ['chat' => $chat] + $keep) }}" class="flex items-center justify-between gap-2 px-4 py-1">
                                @csrf
                                <span class="text-sm text-amber-800">Waiting for a reply: <span x-text="waiting">{{ $chat->waitingFor() }}</span></span>
                                <button class="px-2 min-h-[40px] text-sm font-semibold text-amber-800 hover:underline">No reply needed</button>
                            </form>
                        </div>

                        <div x-ref="list" @click="const pic = $event.target.closest('[data-photo]'); if (pic) { $event.preventDefault(); photo = pic.href }" class="flex-1 min-h-0 overflow-y-auto space-y-2 bg-gray-50 p-3 sm:p-4">
                            @include('whatsapp._messages', ['messages' => $messages])
                        </div>

                        <div class="pb-safe border-t border-gray-200">
                            <form x-show="open" @if (! $window) style="display: none" @endif method="POST" action="{{ route('whatsapp.send', ['chat' => $chat] + $keep) }}" enctype="multipart/form-data"
                                x-ref="form" class="p-2 sm:p-3 space-y-1" @submit="if (sending && ! file) { $event.preventDefault(); return; } sending = true">
                                @csrf
                                <div class="relative">
                                    <div x-show="pick" x-cloak @click.outside="pick = false" class="absolute bottom-full left-0 right-0 z-10 mb-1 max-h-64 overflow-y-auto rounded-xl border border-gray-200 bg-white shadow-lg">
                                        <template x-for="(reply, i) in picks" :key="i">
                                            <button type="button" @click="choose(reply)" class="block w-full text-left px-3 py-2 min-h-[44px] text-sm border-b border-gray-100 last:border-0 hover:bg-gray-50" :class="i === at ? 'bg-brand-50' : ''">
                                                <span class="block font-semibold text-gray-900" x-text="reply.title"></span><span class="block truncate text-gray-500" x-text="reply.body"></span>
                                            </button>
                                        </template>
                                        <p x-show="! picks.length" class="px-3 py-3 text-sm text-gray-500">No quick replies here. The Admin adds them in Settings &gt; WhatsApp.</p>
                                    </div>
                                </div>
                                <div class="flex flex-wrap gap-x-1 text-sm font-medium text-brand-700">
                                    <button type="button" @click.stop="pick = ! pick; at = 0" :aria-expanded="pick" title="Or type / in the message" class="px-2 min-h-[36px] rounded-lg hover:bg-gray-100">Quick replies</button>
                                    @if ($documents->isNotEmpty())
                                        <button type="button" @click="docs = true" class="px-2 min-h-[36px] rounded-lg hover:bg-gray-100">Documents</button>
                                    @endif
                                    @if (App\Support\CaptionAi::whatsAppReady())
                                        <button type="button" @click="draft(@js(route('whatsapp.ai', $chat)))" :disabled="writing" x-text="writing ? 'Writing…' : 'Write with AI'" class="px-2 min-h-[36px] rounded-lg text-accent-600 hover:bg-accent-50">Write with AI</button>
                                    @endif
                                </div>
                                <div x-show="file" x-cloak class="flex items-center gap-2 px-3 py-1.5 rounded-xl bg-gray-100 text-sm text-gray-700">
                                    <x-icon name="paperclip" class="w-4 h-4 shrink-0" /><span class="flex-1 truncate" x-text="file"></span>
                                    <button type="button" @click="$refs.file.value = ''; file = null" class="p-2 rounded-full hover:bg-gray-200" aria-label="Remove file"><x-icon name="x" class="w-4 h-4" /></button>
                                </div>
                                <div class="flex items-end gap-2">
                                    <label class="relative shrink-0 w-11 h-11 rounded-full flex items-center justify-center text-gray-600 hover:bg-gray-100 cursor-pointer focus-within:ring-2 focus-within:ring-brand-600" title="PDF / photo">
                                        <x-icon name="paperclip" class="w-5 h-5" /><span class="sr-only">Add a PDF or photo</span>
                                        <input type="file" name="file" x-ref="file" class="sr-only" accept=".pdf,image/*,.doc,.docx,.xls,.xlsx" @change="file = $event.target.files[0]?.name">
                                    </label>
                                    <textarea name="text" x-ref="text" rows="1" maxlength="4000" placeholder="Type a message" aria-label="Message" @input="typed()" @keydown.enter="enter($event)" @keydown.up="move($event, -1)" @keydown.down="move($event, 1)"
                                        class="flex-1 min-w-0 max-h-40 resize-none border-gray-300 rounded-2xl shadow-sm text-base md:text-sm py-2.5">{{ old('text') }}</textarea>
                                    <button class="shrink-0 px-4 h-11 rounded-full bg-brand-600 text-white text-sm font-semibold" x-text="sending ? 'Sending…' : 'Send'">Send</button>
                                </div>
                                <p class="px-1 text-xs text-green-700" x-text="'24-hour window open until ' + endsText"></p>
                            </form>

                            <div x-show="! open" @if ($window) style="display: none" @endif class="p-3">
                                <div class="flex flex-wrap items-center justify-between gap-3">
                                    <p class="flex-1 min-w-[14rem] text-sm text-gray-600">24-hour window closed: send an approved template, or reply from the WhatsApp app / Web.</p>
                                    <button type="button" @click="template = true" class="px-4 min-h-[44px] rounded-xl bg-brand-600 text-white text-sm font-semibold">Send a template</button>
                                </div>
                            </div>
                        </div>

                        {{-- smaller screens: the details slide over the chat --}}
                        <div x-show="info" x-cloak class="xl:hidden absolute inset-0 z-10">
                            <div class="absolute inset-0 bg-black/30" @click="info = false"></div>
                            <div class="absolute inset-y-0 right-0 w-72 max-w-[85%] overflow-y-auto bg-white pt-safe shadow-xl">
                                <div class="p-4 space-y-4">
                                    <div class="flex justify-end"><button type="button" @click="info = false" class="p-2 rounded-full hover:bg-gray-100" aria-label="Close details"><x-icon name="x" class="w-5 h-5" /></button></div>
                                    @include('whatsapp._details')
                                </div>
                            </div>
                        </div>
                    </section>

                    <aside class="hidden xl:block w-72 shrink-0 border-l border-gray-200 overflow-y-auto p-4 space-y-4" aria-label="Details">
                        @include('whatsapp._details')
                    </aside>
                @endif
            </div>

            @foreach (array_keys(array_filter(['newOpen' => $ready, 'template' => (bool) $chat])) as $box)
                @php($isNew = $box === 'newOpen')
                <div x-show="{{ $box }}" x-cloak class="fixed inset-0 z-50 flex items-center justify-center p-4" role="dialog" aria-modal="true" aria-label="{{ $isNew ? 'New WhatsApp' : 'Send a template' }}">
                    <div class="absolute inset-0 bg-black/40" @click="{{ $box }} = false"></div>
                    <div class="relative card w-full max-w-lg max-h-[90dvh] overflow-y-auto p-5 space-y-3">
                        <div class="flex items-center justify-between gap-2">
                            <h3 class="font-semibold text-lg text-gray-900">{{ $isNew ? 'New WhatsApp' : 'Template to '.$chat->title() }}</h3>
                            <button type="button" @click="{{ $box }} = false" class="p-2 rounded-full hover:bg-gray-100" aria-label="Close"><x-icon name="x" class="w-5 h-5" /></button>
                        </div>
                        @if ($isNew ? $newFailed : $templateFailed)
                            <div class="p-3 rounded bg-red-50 text-red-700 text-sm">{{ $errors->first() }}</div>
                        @endif
                        @if ($isNew)
                            <p class="text-sm text-gray-600">A first message must be an approved template. Once the client replies, you can chat freely for 24 hours.</p>
                        @endif
                        @include('whatsapp._template-form', ['action' => $isNew ? route('whatsapp.new') : route('whatsapp.template', $chat), 'withNumber' => $isNew])
                    </div>
                </div>
            @endforeach

            @if ($chat && $documents->isNotEmpty())
                <div x-show="docs" x-cloak class="fixed inset-0 z-50 flex items-center justify-center p-4" role="dialog" aria-modal="true" aria-label="Send a document">
                    <div class="absolute inset-0 bg-black/40" @click="docs = false"></div>
                    <div class="relative card w-full max-w-lg max-h-[90dvh] overflow-y-auto p-5 space-y-3">
                        <div class="flex items-center justify-between gap-2">
                            <h3 class="font-semibold text-lg text-gray-900">Send a document</h3>
                            <button type="button" @click="docs = false" class="p-2 rounded-full hover:bg-gray-100" aria-label="Close"><x-icon name="x" class="w-5 h-5" /></button>
                        </div>
                        <p class="text-sm text-gray-600">Videos and very big files go as a link that works for {{ App\Models\SalesDocument::LINK_DAYS }} days.</p>
                        @foreach ($documents->groupBy('folder') as $folder => $rows)
                            <div>
                                <h4 class="text-xs font-semibold text-gray-500">{{ $folder }}</h4>
                                @foreach ($rows as $document)
                                    <form method="POST" action="{{ route('whatsapp.document', ['chat' => $chat] + $keep) }}" data-confirm="Send &quot;{{ $document->title }}&quot; to {{ $chat->title() }}?">
                                        @csrf
                                        <input type="hidden" name="document" value="{{ $document->id }}">
                                        <button class="w-full flex items-center justify-between gap-3 py-2 min-h-[44px] border-b border-gray-100 text-left text-sm hover:bg-gray-50">
                                            <span class="min-w-0"><span class="block truncate text-gray-900">{{ $document->title }}</span><span class="text-xs text-gray-500">{{ strtoupper($document->extension()) }} · {{ $document->sizeLabel() }}</span></span>
                                            <span class="font-semibold text-brand-700 shrink-0">Send</span>
                                        </button>
                                    </form>
                                @endforeach
                            </div>
                        @endforeach
                    </div>
                </div>
            @endif
            @if ($chat)
                <div x-show="photo" x-cloak @click="photo = null" class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/90" role="dialog" aria-modal="true" aria-label="Photo">
                    <img :src="photo ?? ''" alt="Photo" class="max-h-full max-w-full rounded">
                    <div class="absolute top-0 right-0 pt-safe"><div class="flex gap-2 p-3">
                        <a :href="photo ? photo + '?download=1' : '#'" @click.stop class="px-4 min-h-[44px] flex items-center rounded-xl text-sm font-semibold" style="background: #fff; color: #111">Download</a>
                        <button type="button" class="px-4 min-h-[44px] rounded-xl text-sm font-semibold" style="background: #fff; color: #111">Close</button>
                    </div></div>
                </div>
            @endif
        </div>
    </div>

    <script>
        // The list keeps itself up to date (a new message moves its chat up)
        function waList(url) {
            return {
                counts: @js($counts), sig: null,
                init() {
                    this.$refs.rows.querySelector('[aria-current]')?.scrollIntoView({ block: 'nearest' });
                    setInterval(() => this.poll(), 10000);
                },
                async poll() {
                    if (document.hidden) return;
                    const res = await fetch(url + (this.sig ? '&sig=' + this.sig : ''), { headers: { Accept: 'application/json' } }).catch(() => null);
                    if (! res || ! res.ok) return;
                    const data = await res.json();
                    if (data.html !== undefined) this.$refs.rows.innerHTML = data.html;
                    if (data.counts) this.counts = data.counts;
                    this.sig = data.sig;
                },
            };
        }
        function waChat(pollUrl, windowEnds, waiting, found, replies) {
            return {
                waiting, replies, pick: false, at: 0, writing: false, sig: null, file: null, sending: false, ends: windowEnds ? new Date(windowEnds) : null, now: new Date(),
                get open() { return !! this.ends && this.ends > this.now; },
                get endsText() {
                    if (! this.ends) return '';
                    const time = this.ends.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
                    return this.ends.toDateString() === this.now.toDateString() ? time : time + ' tomorrow';
                },
                init() {
                    const list = this.$refs.list;
                    list.scrollTop = list.scrollHeight;
                    const hit = found && document.getElementById('m-' + found); // opened from a search: that message
                    if (hit) {
                        list.scrollTop = hit.offsetTop - list.offsetTop - list.clientHeight / 3;
                        hit.firstElementChild.style.outline = '2px solid #F5A800';
                    }
                    // a photo that loads late makes the chat longer: stay at the end when we were there
                    let atEnd = ! hit;
                    list.addEventListener('scroll', () => { atEnd = list.scrollHeight - list.scrollTop - list.clientHeight < 80; });
                    list.addEventListener('load', () => { if (atEnd) list.scrollTop = list.scrollHeight; }, true);
                    setInterval(() => this.poll(), 8000);
                    setInterval(() => { this.now = new Date(); }, 30000);
                },
                grow() {
                    const box = this.$refs.text;
                    box.style.height = 'auto';
                    box.style.height = Math.min(box.scrollHeight + 2, 160) + 'px';
                },
                // Quick replies: the button, or "/" as the first letter (then a word to find one)
                get picks() {
                    const typed = this.$refs.text.value;
                    const find = this.pick && typed.startsWith('/') ? typed.slice(1).toLowerCase() : '';
                    return this.replies.filter((r) => (r.title + ' ' + r.body).toLowerCase().includes(find));
                },
                typed() {
                    this.grow();
                    this.at = 0;
                    this.pick = false; // closed and opened: the list is looked up again for what is typed now
                    if (this.$refs.text.value.startsWith('/')) this.$nextTick(() => { this.pick = true; });
                },
                move(e, by) {
                    if (! this.pick || ! this.picks.length) return;
                    e.preventDefault();
                    this.at = (this.at + by + this.picks.length) % this.picks.length;
                },
                choose(reply) { this.write(reply.body); },
                write(text) {
                    const box = this.$refs.text;
                    box.value = box.value.trim() && ! box.value.startsWith('/') ? box.value.trimEnd() + '\n' + text : text;
                    this.pick = false;
                    this.grow();
                    box.focus();
                },
                async draft(url) {
                    this.writing = true;
                    const res = await fetch(url, { method: 'POST', headers: { Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content } }).catch(() => null);
                    const data = await res?.json().catch(() => null);
                    this.writing = false;
                    if (res?.ok && data?.reply) this.write(data.reply);
                    else appAlert(data?.message || 'AI could not write a reply. Try again.');
                },
                // Enter sends on a computer (Shift + Enter = new line); on a phone Enter stays a new line
                enter(e) {
                    if (this.pick && this.picks.length) {
                        e.preventDefault();
                        this.choose(this.picks[this.at]);
                        return;
                    }
                    if (e.shiftKey || e.isComposing || ! matchMedia('(hover: hover) and (pointer: fine)').matches) return;
                    e.preventDefault();
                    if (! this.sending && (this.$refs.text.value.trim() || this.file)) this.$refs.form.requestSubmit();
                },
                async poll() {
                    if (document.hidden) return;
                    if ([...this.$refs.list.querySelectorAll('audio, video')].some((m) => ! m.paused)) return; // not while a voice message plays
                    const url = pollUrl + (this.sig ? (pollUrl.includes('?') ? '&' : '?') + 'sig=' + encodeURIComponent(this.sig) : '');
                    const res = await fetch(url, { headers: { Accept: 'application/json' } }).catch(() => null);
                    if (! res || ! res.ok) return;
                    const data = await res.json();
                    if (this.sig !== null && data.html !== undefined) {
                        const list = this.$refs.list;
                        const atBottom = list.scrollHeight - list.scrollTop - list.clientHeight < 80;
                        list.innerHTML = data.html;
                        if (atBottom) list.scrollTop = list.scrollHeight;
                    }
                    if (data.window !== undefined) this.ends = data.window ? new Date(data.window) : null;
                    this.waiting = data.waiting;
                    this.sig = data.sig;
                },
            };
        }
    </script>
</x-app-layout>
