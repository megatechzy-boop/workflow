{{-- Today's check in / out + this month's count (Home, Sales Dashboard, the check-in screen) --}}
@php($today = $attendance['today'])
<div class="card p-4 max-w-md">
    <div class="flex items-center justify-between">
        <div class="font-semibold text-gray-900">{{ now()->format('D, d M') }}</div>
        <div class="text-xs text-gray-500">
            {{ now()->format('F') }}: {{ $attendance['month']['present'] ?? 0 }} present · {{ $attendance['month']['half_day'] ?? 0 }} half day · {{ $attendance['month']['leave'] ?? 0 }} leave
        </div>
    </div>
    <div class="mt-3 grid grid-cols-2 gap-2 text-center">
        <div class="rounded-xl px-3 py-2 {{ $today?->check_in_at ? 'bg-brand-50 text-brand-700' : 'bg-gray-50 text-gray-500' }}">
            <div class="text-xs">Check in</div><div class="font-bold">{{ $today?->check_in_at?->format('h:i A') ?? '--:--' }}</div>
        </div>
        <div class="rounded-xl px-3 py-2 {{ $today?->check_out_at ? 'bg-brand-50 text-brand-700' : 'bg-gray-50 text-gray-500' }}">
            <div class="text-xs">Check out</div><div class="font-bold">{{ $today?->check_out_at?->format('h:i A') ?? '--:--' }}</div>
        </div>
    </div>
    @if (! $today?->check_in_at)
        <form method="POST" action="{{ route('attendance.checkIn') }}" class="mt-3">
            @csrf
            @if (! empty($gate))<input type="hidden" name="gate" value="1">@endif
            <button class="w-full py-2.5 min-h-[44px] rounded-xl bg-brand-600 text-white text-sm font-semibold">Check in</button>
        </form>
    @elseif (! $today->check_out_at)
        <form method="POST" action="{{ route('attendance.checkOut') }}" class="mt-3">
            @csrf
            <button class="w-full py-2.5 rounded-xl border border-gray-300 text-sm font-semibold text-gray-700">Check out</button>
        </form>
    @endif
</div>
