<x-app-layout>
    <x-slot name="header">
        <h2 class="font-bold text-2xl text-gray-900 tracking-tight">Follow-ups</h2>
    </x-slot>

    <div class="py-8">
        <div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4">
            @if (session('status'))
                <div class="p-3 rounded bg-green-50 text-green-800 text-sm">{{ session('status') }}</div>
            @endif
            @if ($errors->any())
                <div class="p-3 rounded bg-red-50 text-red-700 text-sm">{{ $errors->first() }}</div>
            @endif
            @foreach ($groups as $title => $rows)
                <div class="card">
                    <div class="px-4 py-2 border-b font-semibold {{ $title === 'Missed' && $rows->isNotEmpty() ? 'text-red-700' : 'text-gray-900' }}">{{ $title }} ({{ $rows->count() }})</div>
                    <div class="divide-y">
                        @forelse ($rows as $followUp)
                            @php($lead = $followUp->lead)
                            <div class="p-4 flex flex-wrap items-center gap-3">
                                <a href="{{ route('crm.leads.show', $lead) }}" class="flex-1 min-w-[12rem]">
                                    <div class="font-semibold text-gray-900">{{ $lead->name }}@if ($lead->business)<span class="font-normal text-gray-500"> · {{ $lead->business }}</span>@endif</div>
                                    <div class="text-xs text-gray-500">
                                        {{ App\Models\LeadFollowUp::TYPES[$followUp->type] }} · {{ $followUp->due_at->format($title === 'Today' ? 'h:i a' : 'd M, h:i a') }}
                                        · {{ App\Models\Lead::STATUSES[$lead->status] }}
                                        @if (auth()->user()->isAdmin()) · {{ $followUp->assignee?->name ?? 'Not assigned' }}@endif
                                    </div>
                                    @if ($followUp->note)<div class="text-sm text-gray-600">{{ $followUp->note }}</div>@endif
                                </a>
                                <div class="flex items-center gap-2">
                                    @include('crm._whatsapp-reminder')
                                    <a href="tel:+{{ $lead->phoneDigits() }}" class="px-3 min-h-[44px] rounded-xl border border-gray-200 text-sm font-semibold text-gray-700 inline-flex items-center gap-1" aria-label="Call {{ $lead->name }}">
                                        <x-icon name="phone" class="w-4 h-4" /> Call</a>
                                    <a href="{{ $lead->whatsappUrl() }}" @if (! $lead->opensInbox()) target="_blank" rel="noopener" @endif class="px-3 min-h-[44px] rounded-xl bg-green-50 text-green-800 text-sm font-semibold inline-flex items-center gap-1" aria-label="WhatsApp {{ $lead->name }}">
                                        <x-icon name="chat" class="w-4 h-4" /> WhatsApp</a>
                                </div>
                            </div>
                        @empty
                            <div class="px-4 py-4 text-sm text-gray-500">Nothing {{ strtolower($title) }}.</div>
                        @endforelse
                    </div>
                </div>
            @endforeach
        </div>
    </div>
</x-app-layout>
