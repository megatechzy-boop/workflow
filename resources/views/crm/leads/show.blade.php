<x-app-layout>
    @php($isAdmin = auth()->user()->isAdmin())
    <x-slot name="header">
        <div class="flex flex-wrap items-center gap-3">
            <a href="{{ route('crm.leads.index') }}" class="text-gray-500 hover:text-brand-600" aria-label="Back to leads"><x-icon name="arrow-left" class="w-5 h-5" /></a>
            <h2 class="font-bold text-2xl text-gray-900 tracking-tight">{{ $lead->name }}</h2>
            <span class="text-xs font-medium px-2 py-0.5 rounded-full {{ App\Models\Lead::STAGE_BADGES[$lead->status] }}">{{ App\Models\Lead::STATUSES[$lead->status] }}</span>
            <a href="{{ route('crm.leads.edit', $lead) }}" class="ms-auto px-4 min-h-[44px] rounded-xl border border-gray-300 text-sm font-semibold text-gray-700 inline-flex items-center">Edit</a>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4">
            @if (session('status'))
                <div class="p-3 rounded bg-green-50 text-green-800 text-sm">{{ session('status') }}</div>
            @endif
            @if ($errors->any())
                <div class="p-3 rounded bg-red-50 text-red-700 text-sm">{{ $errors->first() }}</div>
            @endif

            {{-- Contact + call / WhatsApp --}}
            <div class="card p-4 space-y-3">
                <div class="flex flex-wrap gap-2">
                    <a href="tel:+{{ $lead->phoneDigits() }}" class="flex-1 px-4 min-h-[44px] rounded-xl bg-brand-600 text-white text-sm font-semibold inline-flex items-center justify-center gap-2">
                        <x-icon name="phone" class="w-4 h-4" /> Call {{ $lead->phone }}</a>
                    <a href="{{ $lead->whatsappUrl() }}" @if (! $lead->opensInbox()) target="_blank" rel="noopener" @endif class="flex-1 px-4 min-h-[44px] rounded-xl bg-green-50 text-green-800 text-sm font-semibold inline-flex items-center justify-center gap-2">
                        <x-icon name="chat" class="w-4 h-4" /> WhatsApp</a>
                    @if ($lead->email && auth()->user()->hasPermission(App\Enums\Permission::SalesEmail))
                        {{-- Sales > Email: this lead's conversation (or a new email) from sales@ --}}
                        @php($mails = App\Models\SalesEmail::where('contact_email', strtolower($lead->email))->count())
                        <a href="{{ $mails ? route('crm.email.show', ['address' => strtolower($lead->email)]) : route('crm.email.create', ['lead' => $lead->id]) }}"
                           class="flex-1 px-4 min-h-[44px] rounded-xl bg-blue-50 text-blue-800 text-sm font-semibold inline-flex items-center justify-center gap-2">
                            <x-icon name="mail" class="w-4 h-4" /> Email{{ $mails ? ' ('.$mails.')' : '' }}</a>
                    @endif
                </div>
                @php($salesDocs = App\Models\SalesDocument::orderBy('folder')->orderBy('title')->get())
                @if ($salesDocs->isNotEmpty())
                    {{-- Sales > Documents: opens WhatsApp to this lead with the document's link --}}
                    <details class="text-sm">
                        <summary class="cursor-pointer font-semibold text-green-800 min-h-[44px] inline-flex items-center gap-2">
                            <x-icon name="paperclip" class="w-4 h-4" /> Send a document on WhatsApp</summary>
                        <div class="mt-1 divide-y border rounded-xl">
                            @foreach ($salesDocs as $doc)
                                <a href="https://wa.me/{{ $lead->phoneDigits() }}?text={{ rawurlencode('Hi '.$lead->name.",\n".$doc->shareText()) }}" target="_blank" rel="noopener"
                                    class="flex items-center gap-2 px-3 min-h-[44px] hover:bg-gray-50">
                                    <span class="flex-1 min-w-0 truncate">{{ $doc->title }}</span>
                                    <span class="text-xs text-gray-500">{{ $doc->folder }} · {{ strtoupper($doc->extension()) }}</span>
                                </a>
                            @endforeach
                        </div>
                        <p class="text-xs text-gray-500 mt-1">The link opens without login for {{ App\Models\SalesDocument::LINK_DAYS }} days.</p>
                    </details>
                @endif
                <dl class="grid grid-cols-2 sm:grid-cols-3 gap-3 text-sm">
                    @if ($lead->business)<div><dt class="text-xs text-gray-500">Business</dt><dd>{{ $lead->business }}</dd></div>@endif
                    @if ($lead->alt_phone)<div><dt class="text-xs text-gray-500">Other phone</dt><dd><a href="tel:{{ preg_replace('/[^0-9+]/', '', $lead->alt_phone) }}" class="text-brand-600 hover:underline">{{ $lead->alt_phone }}</a></dd></div>@endif
                    @if ($lead->email)<div><dt class="text-xs text-gray-500">Email</dt><dd class="break-all"><a href="mailto:{{ $lead->email }}" class="text-brand-600 hover:underline">{{ $lead->email }}</a></dd></div>@endif
                    @if ($lead->city)<div><dt class="text-xs text-gray-500">City</dt><dd>{{ $lead->city }}</dd></div>@endif
                    <div><dt class="text-xs text-gray-500">Came from</dt><dd>{{ App\Models\Lead::CHANNELS[$lead->channel] ?? $lead->channel }}@if ($lead->source_detail) · {{ $lead->source_detail }}@endif @if ($lead->source) · {{ $lead->source }}@endif</dd></div>
                    <div><dt class="text-xs text-gray-500">Added</dt><dd>{{ $lead->created_at->format('d M Y, h:i a') }}</dd></div>
                    <div><dt class="text-xs text-gray-500">Assigned to</dt><dd>{{ $lead->assignee?->name ?? 'Not assigned' }}</dd></div>
                    @if ($lead->expected_value)<div><dt class="text-xs text-gray-500">Expected value</dt><dd>₹{{ number_format((float) $lead->expected_value) }}</dd></div>@endif
                    @if ($lead->budget)<div><dt class="text-xs text-gray-500">Budget</dt><dd>{{ $lead->budget }}</dd></div>@endif
                    @if ($lead->timeline)<div><dt class="text-xs text-gray-500">Timeline</dt><dd>{{ $lead->timeline }}</dd></div>@endif
                    @if ($lead->needs)<div class="col-span-2 sm:col-span-3"><dt class="text-xs text-gray-500">Needs</dt><dd>{{ implode(', ', $lead->needs) }}</dd></div>@endif
                    @if ($lead->goal)<div class="col-span-2 sm:col-span-3"><dt class="text-xs text-gray-500">Goal</dt><dd class="whitespace-pre-line">{{ $lead->goal }}</dd></div>@endif
                    @if ($lead->notes)<div class="col-span-2 sm:col-span-3"><dt class="text-xs text-gray-500">Notes</dt><dd class="whitespace-pre-line">{{ $lead->notes }}</dd></div>@endif
                    @if ($lead->remarks)<div class="col-span-2 sm:col-span-3"><dt class="text-xs text-gray-500">Old remarks</dt><dd class="whitespace-pre-line">{{ $lead->remarks }}</dd></div>@endif
                    @if ($lead->lost_reason)<div class="col-span-2 sm:col-span-3"><dt class="text-xs text-gray-500">Lost because</dt><dd>{{ $lead->lost_reason }}</dd></div>@endif
                    @if ($lead->client)<div class="col-span-2 sm:col-span-3"><dt class="text-xs text-gray-500">Client</dt><dd>
                        @if ($isAdmin)<a href="{{ route('clients.edit', $lead->client) }}" class="text-brand-600 hover:underline">{{ $lead->client->name }}</a>@else{{ $lead->client->name }}@endif</dd></div>@endif
                </dl>
            </div>

            @foreach ($lead->audits as $audit)
                @include('crm.leads._audit')
            @endforeach

            {{-- Stage --}}
            <form method="POST" action="{{ route('crm.leads.stage', $lead) }}" class="card p-4 space-y-3" x-data="{ status: @js(old('status', $lead->status)) }">
                @csrf
                <div class="font-semibold text-gray-900">Stage</div>
                <div class="flex flex-wrap gap-2">
                    @foreach (App\Models\Lead::STATUSES as $value => $label)
                        <label class="cursor-pointer">
                            <input type="radio" name="status" value="{{ $value }}" x-model="status" class="sr-only">
                            <span class="px-3 py-1.5 rounded-full text-sm inline-block border"
                                :class="status === @js($value) ? 'bg-brand-600 text-white border-brand-600' : 'bg-white border-gray-200'">{{ $label }}</span>
                        </label>
                    @endforeach
                </div>
                <div x-show="status === 'lost'" x-cloak>
                    <input type="text" name="lost_reason" value="{{ old('lost_reason', $lead->lost_reason) }}" maxlength="500" placeholder="Why lost? (price, not interested, chose someone else…)"
                        class="w-full border-gray-300 rounded-xl shadow-sm text-sm min-h-[44px]" aria-label="Lost reason">
                </div>
                <div class="flex flex-wrap gap-2 items-center">
                    <input type="number" name="expected_value" value="{{ old('expected_value', $lead->expected_value ? (int) $lead->expected_value : '') }}" min="0" step="1"
                        placeholder="Expected ₹ / month" class="border-gray-300 rounded-xl shadow-sm text-sm min-h-[44px] w-48" aria-label="Expected value">
                    <button class="px-4 min-h-[44px] rounded-xl border border-gray-300 text-sm font-semibold text-gray-700">Save stage</button>
                </div>
            </form>

            @if ($isAdmin && $lead->status === 'won' && ! $lead->client)
                <form method="POST" action="{{ route('leads.convert', $lead) }}" class="card p-4 flex flex-wrap items-center justify-between gap-3">
                    @csrf
                    <div class="text-sm text-gray-700">Won: make this lead a client and pick its package.</div>
                    <button class="px-4 min-h-[44px] rounded-xl bg-brand-600 text-white text-sm font-semibold" data-confirm="Make {{ $lead->business ?: $lead->name }} a client?">Make client</button>
                </form>
            @endif

            {{-- Follow-ups --}}
            <div class="card p-4 space-y-3">
                <div class="font-semibold text-gray-900">Follow-ups</div>
                @php($open = $lead->followUps->whereNull('done_at'))
                @forelse ($open as $followUp)
                    @php($late = $followUp->due_at->lt(now()))
                    <div class="flex flex-wrap items-center gap-2 p-3 rounded-xl {{ $late ? 'bg-red-50' : 'bg-gray-50' }}" x-data="{ done: false }">
                        <div class="flex-1 min-w-[12rem] text-sm">
                            <span class="font-semibold">{{ App\Models\LeadFollowUp::TYPES[$followUp->type] }}</span>
                            · <span class="{{ $late ? 'text-red-700 font-medium' : '' }}">{{ $followUp->due_at->format('d M, h:i a') }}{{ $late ? ' (missed)' : '' }}</span>
                            @if ($followUp->note)<div class="text-gray-600">{{ $followUp->note }}</div>@endif
                        </div>
                        @include('crm._whatsapp-reminder')
                        <button type="button" @click="done = !done" class="px-3 min-h-[44px] rounded-xl border border-gray-300 bg-white text-sm font-semibold text-gray-700">Done</button>
                        <form x-show="done" x-cloak method="POST" action="{{ route('crm.follow-ups.done', $followUp) }}" class="w-full flex gap-2">
                            @csrf
                            <input type="text" name="outcome" maxlength="500" placeholder="What happened? (optional)" class="flex-1 border-gray-300 rounded-xl shadow-sm text-sm min-h-[44px]" aria-label="Outcome">
                            <button class="px-4 min-h-[44px] rounded-xl bg-brand-600 text-white text-sm font-semibold">Save</button>
                        </form>
                    </div>
                @empty
                    <div class="text-sm text-gray-500">No follow-up planned.</div>
                @endforelse

                @if ($lead->isOpen())
                    <form method="POST" action="{{ route('crm.leads.follow-ups.store', $lead) }}" class="flex flex-wrap gap-2 pt-2 border-t">
                        @csrf
                        <select name="type" class="border-gray-300 rounded-xl shadow-sm text-sm min-h-[44px]" aria-label="Type">
                            @foreach (App\Models\LeadFollowUp::TYPES as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                        </select>
                        <input type="datetime-local" name="due_at" required value="{{ old('due_at', now()->addDay()->setTime(11, 0)->format('Y-m-d\TH:i')) }}"
                            class="border-gray-300 rounded-xl shadow-sm text-sm min-h-[44px]" aria-label="When">
                        <input type="text" name="note" maxlength="500" placeholder="About (optional)" class="flex-1 min-w-[10rem] border-gray-300 rounded-xl shadow-sm text-sm min-h-[44px]" aria-label="Follow-up note">
                        <button class="px-4 min-h-[44px] rounded-xl bg-brand-600 text-white text-sm font-semibold">Add follow-up</button>
                    </form>
                @endif
            </div>

            {{-- Notes --}}
            <form method="POST" action="{{ route('crm.leads.notes', $lead) }}" class="card p-4 space-y-2" x-data="{ text: @js(old('body', '')) }">
                @csrf
                <div class="font-semibold text-gray-900">Add note</div>
                <div class="flex flex-wrap gap-2">
                    @foreach (App\Models\Lead::QUICK_NOTES as $quick)
                        <button type="button" @click="text = @js($quick)" class="px-3 py-1.5 rounded-full border border-gray-200 bg-white text-xs">{{ $quick }}</button>
                    @endforeach
                </div>
                <textarea name="body" x-model="text" rows="2" required maxlength="2000" placeholder="Call summary, what they said…" class="w-full border-gray-300 rounded-xl shadow-sm text-sm" aria-label="Note"></textarea>
                <button class="px-4 min-h-[44px] rounded-xl border border-gray-300 text-sm font-semibold text-gray-700">Save note</button>
            </form>

            @if ($isAdmin)
                <form method="POST" action="{{ route('crm.leads.assign', $lead) }}" class="card p-4 flex flex-wrap items-center gap-2">
                    @csrf
                    <label for="assigned_to" class="font-semibold text-gray-900">Give to</label>
                    <select id="assigned_to" name="assigned_to" class="flex-1 border-gray-300 rounded-xl shadow-sm text-sm min-h-[44px]">
                        @foreach ($people as $person)
                            <option value="{{ $person->id }}" @selected($lead->assigned_to === $person->id)>{{ $person->name }} · {{ $person->role->label() }}</option>
                        @endforeach
                    </select>
                    <button class="px-4 min-h-[44px] rounded-xl border border-gray-300 text-sm font-semibold text-gray-700">Save</button>
                </form>
            @endif

            @if ($lead->duplicates->isNotEmpty())
                <div class="card p-4 space-y-2">
                    <div class="font-semibold text-gray-900">Enquired again ({{ $lead->duplicates->count() }})</div>
                    @foreach ($lead->duplicates as $again)
                        <div class="text-sm p-3 rounded-xl bg-amber-50">
                            <span class="font-medium">{{ $again->name }}</span> · {{ App\Models\Lead::CHANNELS[$again->channel] ?? $again->channel }} · {{ $again->created_at->format('d M Y, h:i a') }}
                            @if ($again->needs)<div class="text-gray-600">{{ implode(', ', $again->needs) }}</div>@endif
                            @if ($again->goal)<div class="text-gray-600">{{ $again->goal }}</div>@endif
                        </div>
                    @endforeach
                </div>
            @endif

            {{-- History --}}
            <div class="card p-4">
                <div class="font-semibold text-gray-900 mb-3">History</div>
                <ol class="space-y-3">
                    @forelse ($lead->activities as $activity)
                        <li class="text-sm border-l-4 {{ $activity->type === 'note' ? 'border-brand-600' : 'border-gray-200' }} pl-3">
                            <div class="whitespace-pre-line">{{ $activity->body }}</div>
                            <div class="text-xs text-gray-400">{{ $activity->user?->name ?? 'System' }} · {{ $activity->created_at->format('d M, h:i a') }}</div>
                        </li>
                    @empty
                        <li class="text-sm text-gray-500">Nothing yet.</li>
                    @endforelse
                </ol>
            </div>
        </div>
    </div>
</x-app-layout>
