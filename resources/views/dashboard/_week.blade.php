{{-- 2. This week: posts per day, coloured by live status --}}
<section class="card overflow-hidden">
    <div class="px-4 py-3 border-b border-gray-100 flex items-center justify-between">
        <h3 class="font-semibold text-gray-900">This week</h3>
        <a href="{{ route('schedule') }}" class="text-sm text-brand-600 hover:underline">Full schedule</a>
    </div>
    <div class="overflow-x-auto">
        <div class="grid grid-cols-7 min-w-[700px] divide-x divide-gray-100">
            @foreach ($week as ['day' => $day, 'items' => $items])
                <div class="p-2 min-h-[120px] {{ $day->isToday() ? 'bg-brand-50' : '' }}">
                    <div class="text-xs font-semibold {{ $day->isToday() ? 'text-brand-700' : 'text-gray-500' }}">{{ $day->format('D d') }}</div>
                    <div class="mt-2 space-y-1">
                        @foreach ($items as $item)
                            @php([$label, $color] = App\Http\Controllers\ScheduleController::status($item))
                            <a href="{{ route('calendars.show', $item->calendar) }}" title="{{ $label }}" class="block rounded-md px-1.5 py-1 text-[11px] leading-tight {{ $color }}">
                                <span class="font-semibold block truncate">{{ $item->calendar->client->name }}</span>
                                <span class="block truncate">{{ collect($item->formats())->map->label()->implode(', ') }} · {{ $label }}</span>
                            </a>
                        @endforeach
                        @if ($items->isEmpty())
                            <div class="text-[11px] text-gray-400">—</div>
                        @endif
                    </div>
                </div>
            @endforeach
        </div>
    </div>
</section>
