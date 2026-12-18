{{-- Admin's Home: Overview | Sales. Expects $tab ('overview' or 'sales') --}}
<nav class="flex gap-1 p-1 rounded-xl bg-gray-100 w-fit text-sm" aria-label="Dashboard">
    @foreach (['overview' => 'Overview', 'sales' => 'Sales'] as $key => $label)
        <a href="{{ route('dashboard', $key === 'sales' ? ['tab' => 'sales'] : []) }}" @if ($tab === $key) aria-current="page" @endif
            class="px-4 min-h-[40px] inline-flex items-center rounded-lg font-semibold {{ $tab === $key ? 'bg-white shadow-sm text-gray-900' : 'text-gray-600' }}">{{ $label }}</a>
    @endforeach
</nav>
