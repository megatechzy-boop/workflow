{{-- The chats of one page (also sent alone to the open inbox every 10 seconds) --}}
@php($keep = array_filter(['q' => $filters['q'] ?? null, 'show' => $filters['show'] ?? null]))
@forelse ($chats as $row)
    @php($hit = $hits[$row->id] ?? null)
    @php($last = $row->lastMessage)
    @php($on = $row->id === (int) ($active ?? 0))
    @php($who = $people[$row->id] ?? [])
    <a href="{{ route('whatsapp.show', ['chat' => $row] + $keep + ($hit ? ['m' => $hit->id] : [])) }}" @if ($on) aria-current="true" @endif class="flex items-center gap-3 px-3 {{ $on ? 'bg-brand-50' : 'hover:bg-gray-50 active:bg-gray-100' }}">
        <span class="w-11 h-11 rounded-full bg-brand-100 text-brand-700 flex items-center justify-center font-semibold shrink-0">{{ mb_strtoupper(mb_substr($row->name ?: '#', 0, 1)) }}</span>
        <span class="flex-1 min-w-0 py-3 border-b border-gray-100">
            <span class="flex items-baseline justify-between gap-2">
                <span class="truncate {{ $row->unread ? 'font-bold' : 'font-semibold' }} text-gray-900">{{ $row->title() }}</span>
                <span class="text-xs shrink-0 {{ $row->unread ? 'text-brand-700 font-semibold' : 'text-gray-500' }}">{{ $row->last_message_at?->isToday() ? $row->last_message_at->format('h:i A') : ($row->last_message_at?->isYesterday() ? 'Yesterday' : $row->last_message_at?->format('d M')) }}</span>
            </span>
            <span class="flex items-center justify-between gap-2 mt-0.5">
                <span class="truncate text-sm {{ $row->unread ? 'text-gray-900' : 'text-gray-500' }}">
                    @if ($hit)
                        {{ $hit->sent_at->format('d M') }}: {{ Str::excerpt(preg_replace('/\s+/', ' ', $hit->body), trim($filters['q'] ?? ''), ['radius' => 25]) ?? Str::limit($hit->body, 60) }}
                    @else
                        {{ $last && $last->direction === 'out' ? ($last->source === 'phone' ? 'Phone' : ($last->user?->name ?? 'Team')).':' : '' }}
                        {{ $last ? ($last->body ?: ($last->file_name ?: ($last->type === 'audio' ? 'Voice message' : ucfirst($last->type)))) : '' }}
                    @endif
                </span>
                @if ($row->unread)
                    <span class="min-w-[22px] h-[22px] px-1.5 rounded-full bg-brand-600 text-white text-xs font-semibold leading-[22px] text-center shrink-0" aria-label="{{ $row->unread }} unread">{{ $row->unread > 99 ? '99+' : $row->unread }}</span>
                @endif
            </span>
            @if ($who || $row->windowEndsAt() || $row->waiting_since || $row->handler)
                <span class="flex flex-wrap items-center gap-1.5 mt-1 text-[11px] font-medium">
                    @if ($who['client'] ?? null)
                        <span class="px-1.5 py-0.5 rounded-full bg-sky-100 text-sky-800">Client</span>
                    @elseif ($who['lead'] ?? null)
                        <span class="px-1.5 py-0.5 rounded-full bg-amber-100 text-amber-800">Lead</span>
                    @endif
                    @if ($row->windowEndsAt())
                        <span class="px-1.5 py-0.5 rounded-full bg-green-100 text-green-800">24h open</span>
                    @endif
                    @if ($row->waiting_since)
                        <span class="px-1.5 py-0.5 rounded-full {{ $row->waiting_since->lt(now()->subHours(4)) ? 'bg-red-100 text-red-700' : 'bg-gray-100 text-gray-700' }}">Waiting {{ $row->waitingFor() }}</span>
                    @endif
                    @if ($row->handler)
                        <span class="px-1.5 py-0.5 rounded-full bg-gray-100 text-gray-700">{{ $row->handler->name }}</span>
                    @endif
                </span>
            @endif
        </span>
    </a>
@empty
    <p class="px-4 py-8 text-center text-sm text-gray-500">{{ $keep ? 'No chats match.' : 'No chats yet. Messages to the company number show up here.' }}</p>
@endforelse
@if ($chats->hasPages())
    @php($pager = 'px-3 min-h-[40px] flex items-center rounded-xl border border-gray-200 font-medium text-gray-700')
    <div class="flex items-center justify-between gap-2 p-3 text-sm">
        <span>@if ($chats->previousPageUrl()) <a href="{{ $chats->previousPageUrl() }}" class="{{ $pager }}">Newer</a> @endif</span>
        <span class="text-xs text-gray-500">Page {{ $chats->currentPage() }} of {{ $chats->lastPage() }}</span>
        <span>@if ($chats->nextPageUrl()) <a href="{{ $chats->nextPageUrl() }}" class="{{ $pager }}">Older</a> @endif</span>
    </div>
@endif
