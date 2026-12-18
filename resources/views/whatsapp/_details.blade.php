{{-- Who the open chat is with. $who: client / lead of this number; $bills: unpaid bills (Admin only, else null) --}}
@php($client = $who['client'] ?? null)
@php($lead = $who['lead'] ?? null)
@php($button = 'flex items-center justify-center px-3 min-h-[44px] rounded-xl border border-gray-300 text-sm font-semibold text-gray-700 hover:bg-gray-50')
@php($field = 'block w-full border-gray-300 rounded-xl shadow-sm text-base md:text-sm text-gray-900')
@php($save = 'w-full min-h-[44px] rounded-xl bg-brand-600 text-white text-sm font-semibold')
<div class="text-center space-y-1">
    <span class="mx-auto w-16 h-16 rounded-full bg-brand-100 text-brand-700 flex items-center justify-center text-2xl font-semibold">{{ mb_strtoupper(mb_substr($chat->name ?: '#', 0, 1)) }}</span>
    <p class="font-semibold text-gray-900 break-words">{{ $chat->title() }}</p>
    <p class="text-sm text-gray-500">{{ $client ? 'Client' : ($lead ? 'Lead' : 'Not saved as a client or lead') }}</p>
</div>
<div class="flex items-center gap-2" x-data="{ copied: false }">
    <span class="flex-1 min-w-0 px-3 py-2.5 rounded-xl bg-gray-50 text-sm text-gray-900">+{{ $chat->wa_id }}</span>
    <button type="button" class="px-3 min-h-[40px] rounded-xl border border-gray-300 text-sm font-semibold text-gray-700"
        @click="navigator.clipboard.writeText('+{{ $chat->wa_id }}').then(() => { copied = true; setTimeout(() => copied = false, 2000) })" x-text="copied ? 'Copied' : 'Copy'">Copy</button>
</div>

@if ($client)
    <div class="space-y-2">
        @if ($client->name !== $chat->name)
            <p class="text-sm text-gray-700">Client: <span class="font-semibold">{{ $client->name }}</span></p>
        @endif
        @if ($bills !== null)
            <div class="rounded-xl border border-gray-200 p-3 text-sm space-y-1">
                <div class="flex justify-between gap-2 font-semibold text-gray-900"><span>Unpaid bills</span><span class="tabular-nums">₹{{ number_format($bills->sum(fn ($b) => $b->open())) }}</span></div>
                @forelse ($bills as $bill)
                    @php($late = $bill->due_date->lt(today()))
                    <form method="POST" action="{{ route('whatsapp.bill', ['chat' => $chat, 'invoice' => $bill] + $keep) }}" data-confirm="Send bill {{ $bill->number }} (₹{{ number_format($bill->open()) }}) to {{ $chat->title() }}?" class="flex items-center justify-between gap-2">
                        @csrf
                        <span class="min-w-0"><a href="{{ route('admin.billing.show', $bill) }}" class="text-brand-700 hover:underline">{{ $bill->number }}</a>
                            <span class="block text-xs {{ $late ? 'text-red-600' : 'text-gray-500' }}">{{ $late ? 'Late, due' : 'Due' }} {{ $bill->due_date->format('d M') }}</span></span>
                        <button class="px-3 min-h-[40px] rounded-lg text-sm font-semibold text-brand-700 hover:bg-gray-100">Send</button>
                    </form>
                @empty
                    <p class="text-gray-500">Nothing pending.</p>
                @endforelse
            </div>
        @endif
        @if (auth()->user()->hasPermission(App\Enums\Permission::ManageClients))
            <a href="{{ route('clients.edit', $client) }}" class="{{ $button }}">Open client</a>
        @endif
    </div>
@endif
@if ($lead && $crm)
    <div class="space-y-2">
        <dl class="rounded-xl border border-gray-200 p-3 text-sm space-y-2">
            <div class="flex justify-between gap-2"><dt class="text-gray-500">Stage</dt>
                <dd><span class="px-2 py-0.5 rounded-full text-xs font-semibold {{ App\Models\Lead::STAGE_BADGES[$lead->status] ?? '' }}">{{ App\Models\Lead::STATUSES[$lead->status] ?? $lead->status }}</span></dd></div>
            <div class="flex justify-between gap-2"><dt class="text-gray-500">Follow-up</dt>
                <dd class="{{ $lead->isOpen() && $lead->next_follow_up_at?->isPast() ? 'text-red-600 font-semibold' : 'text-gray-900' }}">{{ $lead->isOpen() && $lead->next_follow_up_at ? $lead->next_follow_up_at->format('d M, h:i a') : 'None' }}</dd></div>
            <div class="flex justify-between gap-2"><dt class="text-gray-500">Given to</dt><dd class="text-gray-900 text-right">{{ $lead->assignee?->name ?? 'Nobody' }}</dd></div>
        </dl>
        <a href="{{ route('crm.leads.show', $lead) }}" class="{{ $button }}">Open lead</a>
        <details class="rounded-xl border border-gray-200 text-sm" @if ($errors->has('body')) open @endif>
            <summary class="px-3 min-h-[44px] flex items-center font-semibold text-gray-700 cursor-pointer">Add a note</summary>
            <form method="POST" action="{{ route('crm.leads.notes', $lead) }}" class="px-3 pb-3 space-y-2">
                @csrf
                <textarea name="body" required maxlength="2000" rows="2" aria-label="Note" placeholder="Only the team sees this" class="{{ $field }}">{{ old('body') }}</textarea>
                <button class="{{ $save }}">Save note</button>
            </form>
        </details>
        <details class="rounded-xl border border-gray-200 text-sm" @if ($errors->hasAny(['due_at', 'type'])) open @endif>
            <summary class="px-3 min-h-[44px] flex items-center font-semibold text-gray-700 cursor-pointer">Add a follow-up</summary>
            <form method="POST" action="{{ route('crm.leads.follow-ups.store', $lead) }}" class="px-3 pb-3 space-y-2">
                @csrf
                <input type="datetime-local" name="due_at" required value="{{ old('due_at', now()->addDay()->format('Y-m-d').'T11:00') }}" aria-label="When" class="{{ $field }}">
                <select name="type" aria-label="Type" class="{{ $field }}">
                    @foreach (App\Models\LeadFollowUp::TYPES as $key => $label)
                        <option value="{{ $key }}" @selected(old('type') === $key)>{{ $label }}</option>
                    @endforeach
                </select>
                <input name="note" maxlength="500" value="{{ old('note') }}" placeholder="About what (optional)" aria-label="About what" class="{{ $field }}">
                <button class="{{ $save }}">Save follow-up</button>
            </form>
        </details>
        @if ($notes->isNotEmpty())
            <ul class="space-y-2 text-sm" aria-label="Last notes">
                @foreach ($notes as $note)
                    <li class="rounded-xl bg-gray-50 p-3"><p class="whitespace-pre-line break-words text-gray-900">{{ Str::limit($note->body, 200) }}</p>
                        <p class="text-xs text-gray-500">{{ $note->user?->name ?? 'Team' }} · {{ $note->created_at->format('d M') }}</p></li>
                @endforeach
            </ul>
        @endif
    </div>
@endif
@if (! $client && ! $lead && $crm)
    <details class="rounded-xl border border-gray-200 text-sm" @if ($errors->hasAny(['lead_name', 'business'])) open @endif>
        <summary class="px-3 min-h-[44px] flex items-center font-semibold text-brand-700 cursor-pointer">Add as lead</summary>
        <form method="POST" action="{{ route('whatsapp.add-lead', ['chat' => $chat] + $keep) }}" class="px-3 pb-3 space-y-2">
            @csrf
            <input name="lead_name" required maxlength="100" value="{{ old('lead_name', $chat->name) }}" placeholder="Name" aria-label="Name" class="{{ $field }}">
            <input name="business" maxlength="150" value="{{ old('business') }}" placeholder="Business (optional)" aria-label="Business" class="{{ $field }}">
            @if ($leadPeople->isNotEmpty())
                <select name="assigned_to" aria-label="Give to" class="{{ $field }}">
                    <option value="">Give to: automatic</option>
                    @foreach ($leadPeople as $person)
                        <option value="{{ $person->id }}" @selected((int) old('assigned_to') === $person->id)>{{ $person->name }}</option>
                    @endforeach
                </select>
            @endif
            <button class="{{ $save }}">Add lead</button>
        </form>
    </details>
@endif
@if ($handlers)
    <form method="POST" action="{{ route('whatsapp.assign', ['chat' => $chat] + $keep) }}">
        @csrf
        <label class="block text-sm text-gray-500">Who handles this chat
            <select name="assigned_to" onchange="this.form.submit()" class="{{ $field }} mt-1">
                <option value="">Everyone</option>
                @foreach ($handlers as $person)
                    <option value="{{ $person->id }}" @selected($chat->assigned_to === $person->id)>{{ $person->name }}</option>
                @endforeach
            </select>
        </label>
    </form>
@endif
{{-- free replies from a browser where the company WhatsApp is scanned (up to 4 linked devices) --}}
<a href="https://web.whatsapp.com/send?phone={{ $chat->wa_id }}" target="whatsapp-web" rel="noopener" class="{{ $button }}">WhatsApp Web</a>
