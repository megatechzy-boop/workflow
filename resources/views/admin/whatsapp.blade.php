{{-- Settings > WhatsApp: cards, what needs attention, then Overview (spend) / Templates / Setup. The tab is kept while the browser tab is open --}}
@php($list = collect($templates ?? []))
@php($statusNames = ['APPROVED' => 'Approved', 'PENDING' => 'In review', 'REJECTED' => 'Rejected', 'PAUSED' => 'Paused', 'DISABLED' => 'Disabled'])
@php($group = fn ($status) => ['APPROVED' => 'approved', 'REJECTED' => 'stopped', 'PAUSED' => 'stopped', 'DISABLED' => 'stopped'][$status] ?? 'review')
@php($groups = $list->countBy(fn ($t) => $group($t['status'])))
@php($title = fn ($name) => $readyTemplates[$name]['label'] ?? str($name)->replace('_', ' ')->ucfirst()->toString())
@php($missing = is_array($templates) ? collect($readyTemplates)->except($list->pluck('name')->all()) : collect())
@php($stopped = $list->filter(fn ($t) => $group($t['status']) === 'stopped'))
@php($quality = strtoupper((string) ($info['quality_rating'] ?? '')))
@php($now = $spend[now()->format('F Y')] ?? null)
@php($before = $spend[now()->subMonthNoOverflow()->format('F Y')] ?? null)
@php($rupees = fn ($s) => ($s['currency'] === 'INR' ? '₹' : $s['currency'].' ').number_format($s['cost'], 2))
<x-app-layout>
    <x-slot name="header">
        <h2 class="font-bold text-2xl text-gray-900 tracking-tight">WhatsApp</h2>
    </x-slot>

    <div class="py-6">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-5"
            x-data="{ tab: @js(! $ready ? 'setup' : ($errors->hasAny(['name', 'body', 'examples', 'category', 'header']) ? 'templates' : ($errors->hasAny(['reply_title', 'reply_body']) ? 'replies' : ($errors->hasAny(['greeting', 'buttons', 'buttons.*']) ? 'menu' : null)))) || sessionStorage.getItem('waTab') || 'overview',
                go(t) { this.tab = t; sessionStorage.setItem('waTab', t); } }">
            @if (session('status'))
                <div class="p-3 rounded bg-green-50 text-green-800 text-sm">{{ session('status') }}</div>
            @endif
            @if ($errors->any())
                <div class="p-3 rounded bg-red-50 text-red-700 text-sm">{{ $errors->first() }}</div>
            @endif

            @if (! $ready)
                <div class="p-3 rounded bg-amber-50 text-amber-800 text-sm">Not set up. Put WHATSAPP_TOKEN, WHATSAPP_WABA_ID, WHATSAPP_PHONE_ID and WHATSAPP_VERIFY_TOKEN in the server .env.</div>
            @else
                <div class="grid grid-cols-2 xl:grid-cols-4 gap-3 sm:gap-4">
                    <div class="card p-4 sm:p-5 min-w-0">
                        <div class="text-sm text-gray-500">Number</div>
                        <div class="mt-2 text-xl sm:text-3xl font-bold {{ $info ? 'text-green-700' : 'text-red-600' }}">{{ $info ? 'Connected' : 'Error' }}</div>
                        @if ($info)
                            <div class="mt-1 text-xs text-gray-500">{{ $info['display_phone_number'] ?? '-' }} · {{ $info['verified_name'] ?? '-' }}</div>
                            <div class="text-xs {{ ['RED' => 'text-red-600 font-semibold', 'YELLOW' => 'text-amber-700 font-semibold'][$quality] ?? 'text-gray-500' }}">Quality: {{ ['GREEN' => 'High', 'YELLOW' => 'Medium', 'RED' => 'Low'][$quality] ?? 'Not rated yet' }}</div>
                        @endif
                    </div>
                    <div class="card p-4 sm:p-5 min-w-0">
                        <div class="text-sm text-gray-500">Spend this month</div>
                        <div class="mt-2 text-xl sm:text-3xl font-bold text-gray-900 tabular-nums">{{ $now ? $rupees($now) : '-' }}</div>
                        <div class="mt-1 text-xs text-gray-500">{{ $before ? $rupees($before).' in '.now()->subMonthNoOverflow()->format('F') : 'From Meta, before GST' }}</div>
                    </div>
                    <div class="card p-4 sm:p-5 min-w-0">
                        <div class="text-sm text-gray-500">Messages this month</div>
                        <div class="mt-2 text-xl sm:text-3xl font-bold text-gray-900 tabular-nums">{{ $now ? number_format($now['paid'] + $now['free']) : '-' }}</div>
                        <div class="mt-1 text-xs text-gray-500">{{ $now ? number_format($now['paid']).' paid, '.number_format($now['free']).' free' : 'No numbers from Meta' }}</div>
                    </div>
                    <button type="button" @click="go('templates')" class="card p-4 sm:p-5 min-w-0 flex flex-col items-start text-left hover:bg-gray-50">
                        <div class="text-sm text-gray-500">Templates approved</div>
                        <div class="mt-2 text-xl sm:text-3xl font-bold text-gray-900 tabular-nums">{{ is_array($templates) ? ($groups['approved'] ?? 0).' of '.$list->count() : '-' }}</div>
                        <div class="mt-1 text-xs {{ $stopped->isNotEmpty() ? 'text-red-600 font-semibold' : 'text-gray-500' }}">{{ $groups['review'] ?? 0 }} in review, {{ $stopped->count() }} not usable</div>
                    </button>
                </div>

                @if ($error || $templatesError || $spendError || in_array($quality, ['YELLOW', 'RED'], true) || $missing->isNotEmpty() || $stopped->isNotEmpty())
                    <section class="card overflow-hidden">
                        <h3 class="px-4 py-3 border-b border-gray-100 font-semibold text-gray-900">Needs attention</h3>
                        <div class="divide-y divide-gray-100 text-sm">
                            @foreach (array_filter(['Number' => $error, 'Templates' => $templatesError, 'Spend' => $spendError]) as $what => $said)
                                <p class="px-4 py-3 text-red-700 break-words">{{ $what }}: Meta said: {{ $said }}</p>
                            @endforeach
                            @if (in_array($quality, ['YELLOW', 'RED'], true))
                                <p class="px-4 py-3 text-amber-700">Meta rates the number's quality {{ $quality === 'RED' ? 'Low' : 'Medium' }}: people blocked or reported messages. Send fewer offers for some days.</p>
                            @endif
                            @foreach ($stopped as $t)
                                <button type="button" @click="go('templates')" class="w-full flex items-center gap-3 px-4 py-3 text-left hover:bg-gray-50">
                                    <span class="flex-1 min-w-0"><span class="block font-medium text-gray-900">{{ $title($t['name']) }}</span>
                                        <span class="block text-red-700">{{ $statusNames[$t['status']] }}{{ $t['reason'] ? ': '.str_replace('_', ' ', strtolower($t['reason'])) : '' }}</span></span>
                                    <x-icon name="chevron-right" class="w-4 h-4 text-gray-400 shrink-0" />
                                </button>
                            @endforeach
                            @if ($missing->isNotEmpty())
                                <form method="POST" action="{{ route('admin.whatsapp.templates.ready') }}" class="px-4 py-3 flex flex-wrap items-center justify-between gap-3">
                                    @csrf
                                    <div class="min-w-0"><div class="font-medium text-gray-900">{{ $missing->count() }} ready {{ Str::plural('template', $missing->count()) }} not sent to Meta yet</div>
                                        <div class="text-gray-500">{{ $missing->pluck('label')->implode(', ') }}</div></div>
                                    <button class="px-4 py-2 rounded-xl bg-brand-600 text-white text-sm font-semibold min-h-[44px]">Add the app's ready templates</button>
                                </form>
                            @endif
                        </div>
                    </section>
                @endif

                <div class="flex gap-1 p-1 rounded-xl bg-gray-100 w-fit max-w-full overflow-x-auto text-sm" role="tablist" aria-label="WhatsApp settings">
                    @foreach (['overview' => 'Overview', 'templates' => 'Templates', 'replies' => 'Quick replies', 'menu' => 'Auto menu', 'setup' => 'Setup'] as $key => $name)
                        <button type="button" role="tab" @click="go('{{ $key }}')" :aria-selected="tab === '{{ $key }}'" class="px-4 min-h-[40px] rounded-lg font-medium whitespace-nowrap shrink-0"
                            :class="tab === '{{ $key }}' ? 'bg-white shadow-sm text-gray-900' : 'text-gray-600 hover:text-gray-900'">{{ $name }}</button>
                    @endforeach
                </div>

                {{-- What Meta charged (pricing_analytics) + the app's automatic client messages --}}
                <div x-show="tab === 'overview'" x-cloak class="grid lg:grid-cols-3 gap-5 items-start">
                    <section class="card p-4 space-y-4 lg:col-span-2 min-w-0">
                        <div>
                            <h3 class="font-semibold text-gray-900">Spend</h3>
                            <p class="text-xs text-gray-500">From Meta, before GST. Meta's numbers come 1–2 days late. The real bill: Meta Business Suite &gt; Billing.</p>
                        </div>
                        <div class="grid sm:grid-cols-2 gap-3 items-start">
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
                    </section>

                    <section class="card p-4 space-y-2 min-w-0">
                        <h3 class="font-semibold text-gray-900">Automatic messages to clients this month</h3>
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
                    </section>
                </div>

                <div x-show="tab === 'templates'" x-cloak class="space-y-4">
                    <p class="text-sm text-gray-600">Needed for the first message to a number and after 24 hours. Utility (≈ ₹0.12 each) is for an update the customer expects; with an offer Meta makes it Marketing (≈ ₹0.86).</p>

                    <details class="card p-4" @if ($errors->has('examples') || old('body')) open @endif>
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

                    @if (is_array($templates))
                        <section class="card overflow-hidden" x-data="{ filter: 'all', search: '', rows: @js($list->map(fn ($t) => [$group($t['status']), strtolower($title($t['name']).' '.$t['name'].' '.$t['body'])])->values()),
                            show(i) { return (this.filter === 'all' || this.rows[i][0] === this.filter) && this.rows[i][1].includes(this.search.trim().toLowerCase()); } }">
                            <div class="p-3 border-b border-gray-100 flex flex-wrap items-center gap-3">
                                <div class="flex flex-wrap gap-2 text-sm" role="group" aria-label="Status">
                                    @foreach (['all' => 'All', 'approved' => 'Approved', 'review' => 'In review', 'stopped' => 'Rejected / stopped'] as $key => $name)
                                        <button type="button" @click="filter = '{{ $key }}'" :aria-pressed="filter === '{{ $key }}'" class="px-3 min-h-[40px] rounded-xl border font-medium"
                                            :class="filter === '{{ $key }}' ? 'border-brand-600 bg-brand-50 text-brand-700' : 'border-gray-200 text-gray-700'">{{ $name }} {{ $key === 'all' ? $list->count() : ($groups[$key] ?? 0) }}</button>
                                    @endforeach
                                </div>
                                <input type="search" x-model="search" placeholder="Search templates" aria-label="Search templates" class="w-full sm:w-64 sm:ml-auto rounded-xl border-gray-300 text-sm min-h-[40px]">
                            </div>
                            @foreach ($list as $t)
                                <details x-show="show({{ $loop->index }})" class="group border-b border-gray-100 last:border-0">
                                    <summary class="flex items-center gap-3 px-4 py-3 cursor-pointer hover:bg-gray-50 list-none">
                                        <span class="flex-1 min-w-0">
                                            <span class="block font-medium text-gray-900">{{ $title($t['name']) }}</span>
                                            <span class="block text-xs text-gray-500 break-words">{{ $t['name'] }} · <span class="{{ $t['category'] === 'MARKETING' ? 'text-amber-700 font-semibold' : '' }}">{{ ucfirst(strtolower($t['category'])) }}</span>{{ $t['header'] === 'DOCUMENT' ? ' · PDF' : '' }} · {{ $t['language'] }}</span>
                                        </span>
                                        <span class="shrink-0 px-2 py-1 rounded-full text-xs font-semibold {{ ['approved' => 'bg-green-100 text-green-800', 'stopped' => 'bg-red-100 text-red-800', 'review' => 'bg-amber-100 text-amber-800'][$group($t['status'])] }}">{{ $statusNames[$t['status']] ?? $t['status'] }}</span>
                                        <x-icon name="chevron-right" class="w-4 h-4 text-gray-400 shrink-0 transition-transform group-open:rotate-90" />
                                    </summary>
                                    <div class="px-4 pb-4 space-y-3 text-sm">
                                        @if ($t['reason'])
                                            <p class="text-red-700">Reason: {{ str_replace('_', ' ', strtolower($t['reason'])) }}</p>
                                        @endif
                                        <p class="p-3 rounded-xl bg-gray-50 text-gray-800 whitespace-pre-line break-words max-w-2xl">{{ $t['body'] }}</p>
                                        <form method="POST" action="{{ route('admin.whatsapp.templates.destroy') }}">
                                            @csrf @method('DELETE')
                                            <input type="hidden" name="name" value="{{ $t['name'] }}">
                                            <button data-confirm="Delete template {{ $t['name'] }}? Meta does not allow the same name again for 30 days." class="px-3 min-h-[40px] rounded-xl border border-gray-200 text-sm text-red-700">Delete</button>
                                        </form>
                                    </div>
                                </details>
                            @endforeach
                            <p x-show="! rows.some((row, i) => show(i))" x-cloak class="px-4 py-6 text-center text-sm text-gray-500">No templates here.</p>
                        </section>
                    @endif
                </div>
            @endif

            @if ($ready)
                <section x-show="tab === 'menu'" x-cloak class="card p-4 space-y-4 max-w-3xl">
                    <div>
                        <h3 class="font-semibold text-gray-900">Auto menu <span class="ml-1 px-2 py-0.5 rounded-full text-xs font-semibold {{ $menu->enabled ? 'bg-green-100 text-green-800' : 'bg-gray-100 text-gray-700' }}">{{ $menu->enabled ? 'On' : 'Off' }}</span></h3>
                        <p class="text-sm text-gray-600">A new number's first message gets this answer at once, with the buttons. Never sent to clients, leads, or numbers saved in the phone. The chat still waits for the team in "Needs reply".</p>
                        <p class="text-sm text-gray-600">If the WhatsApp Business app has its own greeting message on, turn that off first, or people get two.</p>
                    </div>
                    <form method="POST" action="{{ route('admin.whatsapp.menu') }}" class="space-y-4">
                        @csrf @method('PUT')
                        <label class="flex items-center gap-2 min-h-[44px] text-sm font-semibold text-gray-900">
                            <input type="checkbox" name="enabled" value="1" class="w-5 h-5 rounded border-gray-300 text-brand-600" @checked(old('greeting') !== null ? old('enabled') : $menu->enabled)> Send the auto menu to new numbers</label>
                        <label class="block text-sm font-medium text-gray-700">First message (<code>{name}</code> = their first name)
                            <textarea name="greeting" required maxlength="1000" rows="3" class="mt-1 block w-full border-gray-300 rounded-xl shadow-sm text-sm font-normal">{{ old('greeting', $menu->greeting) }}</textarea></label>
                        @for ($i = 0; $i < App\Models\WhatsAppMenu::BUTTONS; $i++)
                            <fieldset class="space-y-2">
                                <legend class="text-sm font-medium text-gray-700">Button {{ $i + 1 }}{{ $i ? ' (optional)' : '' }}</legend>
                                <input name="buttons[{{ $i }}][title]" maxlength="{{ App\Models\WhatsAppMenu::TITLE_MAX }}" value="{{ old("buttons.$i.title", $menu->buttons[$i]['title'] ?? '') }}" placeholder="Name, max {{ App\Models\WhatsAppMenu::TITLE_MAX }} letters" aria-label="Button {{ $i + 1 }} name" class="block w-full border-gray-300 rounded-xl shadow-sm text-sm min-h-[44px]">
                                <textarea name="buttons[{{ $i }}][answer]" maxlength="1000" rows="2" placeholder="Answer when it is tapped" aria-label="Button {{ $i + 1 }} answer" class="block w-full border-gray-300 rounded-xl shadow-sm text-sm">{{ old("buttons.$i.answer", $menu->buttons[$i]['answer'] ?? '') }}</textarea>
                            </fieldset>
                        @endfor
                        <button class="px-4 min-h-[44px] rounded-xl bg-brand-600 text-white text-sm font-semibold">Save</button>
                    </form>
                </section>
                <section x-show="tab === 'replies'" x-cloak class="card p-4 space-y-4 max-w-3xl">
                    <div>
                        <h3 class="font-semibold text-gray-900">Quick replies</h3>
                        <p class="text-sm text-gray-600">Answers the team picks in a chat (Quick replies, or type / in the message). <code>{name}</code> becomes the client's first name. They work inside the 24-hour window.</p>
                    </div>
                    @foreach ($replies as $reply)
                        <details class="border-b border-gray-100">
                            <summary class="py-2 min-h-[44px] cursor-pointer text-sm"><span class="font-semibold text-gray-900">{{ $reply->title }}</span> <span class="text-gray-500">{{ Str::limit($reply->body, 80) }}</span></summary>
                            <form method="POST" action="{{ route('admin.whatsapp.replies.update', $reply) }}" class="space-y-2 pb-2">
                                @csrf @method('PUT')
                                <input name="reply_title" required maxlength="60" value="{{ $reply->title }}" aria-label="Name" class="block w-full border-gray-300 rounded-xl shadow-sm text-sm min-h-[44px]">
                                <textarea name="reply_body" required maxlength="1000" rows="3" aria-label="Message" class="block w-full border-gray-300 rounded-xl shadow-sm text-sm">{{ $reply->body }}</textarea>
                                <button class="px-4 min-h-[44px] rounded-xl bg-brand-600 text-white text-sm font-semibold">Save</button>
                            </form>
                            <form method="POST" action="{{ route('admin.whatsapp.replies.destroy', $reply) }}" data-confirm="Delete &quot;{{ $reply->title }}&quot;?" class="pb-3">
                                @csrf @method('DELETE')
                                <button class="text-sm text-red-600 hover:underline min-h-[40px]">Delete</button>
                            </form>
                        </details>
                    @endforeach
                    <form method="POST" action="{{ route('admin.whatsapp.replies.store') }}" class="space-y-2">
                        @csrf
                        <h4 class="text-sm font-semibold text-gray-900">Add a quick reply</h4>
                        <input name="reply_title" required maxlength="60" value="{{ old('reply_title') }}" placeholder="Name, e.g. Office hours" aria-label="Name" class="block w-full border-gray-300 rounded-xl shadow-sm text-sm min-h-[44px]">
                        <textarea name="reply_body" required maxlength="1000" rows="3" placeholder="Hi {name}, we are open Monday to Saturday…" aria-label="Message" class="block w-full border-gray-300 rounded-xl shadow-sm text-sm">{{ old('reply_body') }}</textarea>
                        <button class="px-4 min-h-[44px] rounded-xl bg-brand-600 text-white text-sm font-semibold">Add</button>
                    </form>
                </section>
            @endif

            <div @if ($ready) x-show="tab === 'setup'" x-cloak @endif class="space-y-4">
                <div class="grid lg:grid-cols-2 gap-5 items-start">
                    <section class="card p-4 space-y-3 min-w-0">
                        <h3 class="font-semibold text-gray-900">Webhook (Meta app &gt; WhatsApp &gt; Configuration)</h3>
                        <p class="text-sm text-gray-700">Callback URL: <code class="bg-gray-100 px-1 rounded break-all">{{ $webhook }}</code></p>
                        <p class="text-sm text-gray-700">Verify token: the WHATSAPP_VERIFY_TOKEN from the .env {{ $hasVerifyToken ? '(set)' : '(not set yet)' }}.</p>
                        <p class="text-sm text-gray-700">Webhook fields: messages, smb_message_echoes, history, smb_app_state_sync.</p>
                        <p class="text-sm text-gray-700">{{ number_format($chats) }} {{ Str::plural('chat', $chats) }}. Last message in: {{ $lastIn ? \Illuminate\Support\Carbon::parse($lastIn)->diffForHumans() : 'none yet' }}.</p>
                        @if ($ready)
                            <form method="POST" action="{{ route('admin.whatsapp.connect') }}" class="space-y-3 border-t border-gray-100 pt-3">
                                @csrf
                                <label class="flex items-start gap-2 text-sm text-gray-700">
                                    <input type="checkbox" name="sync" value="1" class="mt-1 rounded border-gray-300">
                                    <span>Also bring in the phone's contacts and the last 6 months of chats (Meta allows this only once, within 24 hours of linking the number).</span>
                                </label>
                                <button class="px-4 py-2 rounded-xl bg-brand-600 text-white text-sm font-semibold min-h-[44px]">Connect webhook</button>
                            </form>
                        @endif
                    </section>

                    <section class="card p-4 space-y-3 min-w-0">
                        <h3 class="font-semibold text-gray-900">Link the WhatsApp Business app number</h3>
                        @if ($info)
                            <p class="text-sm {{ ($info['is_on_biz_app'] ?? false) ? 'text-green-700' : 'text-amber-700' }}">WhatsApp app too: {{ ($info['is_on_biz_app'] ?? false) ? 'Yes (phone + Web keep working)' : 'No / unknown' }}</p>
                        @endif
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
                    </section>
                </div>
                <p class="text-xs text-gray-500">Who can chat: Admins and anyone with "WhatsApp inbox" (Roles, or Users &gt; Edit). Groups are not synced by WhatsApp.</p>
            </div>
        </div>
    </div>
</x-app-layout>
