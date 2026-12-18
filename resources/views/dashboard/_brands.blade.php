{{-- 3. Brands this month: live vs planned (and the package quota) --}}
<section class="card overflow-hidden">
    <div class="px-4 py-3 border-b border-gray-100 flex items-center justify-between">
        <h3 class="font-semibold text-gray-900">Brands · {{ now()->format('F') }}</h3>
        <span class="flex items-center gap-3 text-xs text-gray-500">
            <span class="flex items-center gap-1"><span class="w-2 h-2 rounded-full bg-brand-600"></span>Live</span>
            <span class="flex items-center gap-1"><span class="w-2 h-2 rounded-full bg-green-400"></span>Ready</span>
        </span>
    </div>
    <div class="divide-y divide-gray-100">
        @foreach ($brands as $b)
            @php($total = max($b['planned'], 1))
            <a href="{{ $b['url'] }}" class="block px-4 py-3 hover:bg-gray-50">
                <div class="flex items-baseline justify-between gap-3">
                    <span class="font-medium text-gray-900 truncate">{{ $b['name'] }}</span>
                    <span class="text-sm text-gray-600 tabular-nums shrink-0">
                        <strong class="text-gray-900">{{ $b['live'] }}</strong> / {{ $b['planned'] }} live
                        @if ($showBehind ?? false)@if ($b['behind'])<span class="text-red-600"> · {{ $b['behind'] }} behind</span>@endif @endif
                        @if ($b['quota'])<span class="text-gray-400"> · package {{ $b['quota'] }}</span>@endif
                    </span>
                </div>
                <div class="mt-2 flex h-2 rounded-full overflow-hidden bg-gray-100">
                    <div class="bg-brand-600" style="width: {{ $b['live'] / $total * 100 }}%"></div>
                    <div class="bg-green-400" style="width: {{ $b['ready'] / $total * 100 }}%"></div>
                </div>
            </a>
        @endforeach
    </div>
</section>
