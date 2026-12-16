{{-- Next to Log out (sidebar + phone "More"): today's check in time + Check out. Not for the Customer. --}}
@php($day = auth()->user()->role === \App\Enums\Role::Client ? null
    : \App\Models\Attendance::where('user_id', auth()->id())->whereDate('date', today())->whereNotNull('check_in_at')->first())
@if ($day)
    <div class="flex items-center justify-between gap-2 px-3 py-1.5 text-xs text-gray-600 {{ $class ?? '' }}">
        <span class="inline-flex items-center gap-1.5">
            <x-icon name="tick" class="w-4 h-4 text-brand-600" />
            In <b class="text-gray-900">{{ $day->check_in_at->format('h:i A') }}</b>@if ($day->check_out_at) · Out <b class="text-gray-900">{{ $day->check_out_at->format('h:i A') }}</b>@endif
        </span>
        @if (! $day->check_out_at)
            <form method="POST" action="{{ route('attendance.checkOut') }}">
                @csrf
                <button class="px-2.5 min-h-[32px] rounded-lg border border-gray-300 font-semibold text-gray-700 hover:bg-gray-50">Check out</button>
            </form>
        @endif
    </div>
@endif
