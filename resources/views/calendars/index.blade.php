<x-app-layout>
    <x-slot name="header">
        <div class="flex items-center justify-between">
            <h2 class="font-bold text-2xl text-gray-900 tracking-tight">Content Calendars</h2>
            <div class="flex flex-wrap gap-2">
                @if (auth()->user()->hasPermission(App\Enums\Permission::QuickPost))
                    <a href="{{ route('contents.quick') }}" class="inline-flex items-center px-4 py-2 border border-brand-600 rounded-xl text-sm font-semibold text-brand-700 hover:bg-brand-50 min-h-[44px]">+ Quick post</a>
                @endif
                @can('create', App\Models\Calendar::class)
                    <a href="{{ route('calendars.create') }}" class="inline-flex items-center px-4 py-2 bg-brand-600 rounded-xl text-sm font-semibold text-white hover:bg-brand-700 min-h-[44px]">+ New Calendar</a>
                @endcan
            </div>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-4">
            @if (session('status'))
                <div class="p-3 rounded bg-green-50 text-green-800 text-sm">{{ session('status') }}</div>
            @endif

            {{-- Month tabs: last / this / next month (+ the one after), old to new; other months in "More months"; a dot = a calendar still waiting --}}
            @if ($months->isNotEmpty())
                <nav class="flex items-center gap-2 overflow-x-auto pb-1 -mx-4 px-4 sm:mx-0 sm:px-0" aria-label="Month">
                    @foreach ($tabs->sortKeys() as $m)
                        <a href="{{ request()->fullUrlWithQuery(['month' => $m['key'], 'page' => null]) }}" @if ($month === $m['key']) aria-current="page" @endif
                            class="shrink-0 inline-flex items-center gap-2 px-4 min-h-[44px] rounded-full border text-sm font-semibold whitespace-nowrap
                                {{ $month === $m['key'] ? 'bg-brand-600 border-brand-600 text-white' : 'border-gray-300 text-gray-700 hover:bg-gray-50' }}">
                            {{ $m['label'] }}
                            <span class="{{ $month === $m['key'] ? 'text-white/80' : 'text-gray-500' }}">{{ $m['count'] }}</span>
                            @if ($m['waiting'])<span class="w-2 h-2 rounded-full bg-accent-500" title="Waiting for approval"></span>@endif
                        </a>
                    @endforeach
                    @if ($older->isNotEmpty())
                        @php($inOlder = $older->has($month))
                        <form method="GET" class="shrink-0">
                            @foreach (request()->except(['month', 'page']) as $key => $value)
                                @if (is_string($value))<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endif
                            @endforeach
                            <select name="month" onchange="this.form.submit()" aria-label="More months"
                                class="rounded-full text-sm font-semibold min-h-[44px] {{ $inOlder ? 'bg-brand-600 border-brand-600 text-white' : 'border-gray-300 text-gray-700' }}">
                                <option value="" @selected(! $inOlder) disabled>More months ({{ $older->count() }})</option>
                                @foreach ($older as $m)
                                    <option value="{{ $m['key'] }}" @selected($month === $m['key'])>{{ $m['label'] }} · {{ $m['count'] }}{{ $m['waiting'] ? ' · waiting' : '' }}</option>
                                @endforeach
                            </select>
                            <noscript><button class="px-3 py-2 border rounded-xl">Go</button></noscript>
                        </form>
                    @endif
                    <a href="{{ request()->fullUrlWithQuery(['month' => 'all', 'page' => null]) }}" @if ($month === 'all') aria-current="page" @endif
                        class="shrink-0 inline-flex items-center px-4 min-h-[44px] rounded-full border text-sm font-semibold
                            {{ $month === 'all' ? 'bg-brand-600 border-brand-600 text-white' : 'border-gray-300 text-gray-700 hover:bg-gray-50' }}">All</a>
                </nav>
            @endif

            <form method="GET" class="flex flex-wrap gap-2">
                <input type="hidden" name="month" value="{{ $month }}">
                @if ($clients->isNotEmpty())
                    <select name="client_id" class="border-gray-300 rounded-xl shadow-sm focus:border-brand-500 focus:ring-brand-500 text-sm">
                        <option value="">All clients</option>
                        @foreach ($clients as $c)
                            <option value="{{ $c->id }}" @selected(request('client_id') == $c->id)>{{ $c->name }}</option>
                        @endforeach
                    </select>
                @endif
                <select name="status" class="border-gray-300 rounded-xl shadow-sm focus:border-brand-500 focus:ring-brand-500 text-sm">
                    <option value="">All statuses</option>
                    @foreach ($statuses as $s)
                        <option value="{{ $s->value }}" @selected(request('status') === $s->value)>{{ $s->label() }}</option>
                    @endforeach
                </select>
                <x-secondary-button type="submit">Filter</x-secondary-button>
            </form>

            {{-- Phone: tappable cards --}}
            <div class="md:hidden space-y-3">
                @forelse ($calendars as $calendar)
                    <a href="{{ route('calendars.show', $calendar) }}" class="card flex items-center justify-between gap-3 p-4 active:bg-gray-50">
                        <div class="min-w-0">
                            <div class="font-semibold truncate">{{ $calendar->client->name }}</div>
                            <div class="text-sm text-gray-600">{{ $calendar->month->format('F Y') }} · {{ $calendar->items_count }} posts</div>
                        </div>
                        <span class="shrink-0 max-w-[55%] px-2.5 py-1 rounded-2xl text-xs font-semibold text-right {{ $calendar->statusColor() }}">{{ $calendar->statusLabel() }}</span>
                    </a>
                @empty
                    <p class="card p-6 text-center text-gray-500">No calendars yet.</p>
                @endforelse
            </div>

            <div class="card overflow-x-auto hidden md:block">
                <table class="min-w-full text-sm">
                    <thead class="bg-gray-50 text-left text-gray-600">
                        <tr>
                            <th class="px-4 py-3">Client</th>
                            <th class="px-4 py-3">Month</th>
                            <th class="px-4 py-3">Posts</th>
                            <th class="px-4 py-3">Status</th>
                            <th class="px-4 py-3 text-right"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        @forelse ($calendars as $calendar)
                            <tr>
                                <td class="px-4 py-3 font-medium">{{ $calendar->client->name }}</td>
                                <td class="px-4 py-3">{{ $calendar->month->format('F Y') }}</td>
                                <td class="px-4 py-3">{{ $calendar->items_count }}</td>
                                <td class="px-4 py-3"><span class="inline-block px-2 py-1 rounded text-xs {{ $calendar->statusColor() }}">{{ $calendar->statusLabel() }}</span></td>
                                <td class="px-4 py-3 text-right"><a href="{{ route('calendars.show', $calendar) }}" class="text-brand-600 hover:underline">Open</a></td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="px-4 py-6 text-center text-gray-500">No calendars yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            {{ $calendars->links() }}
        </div>
    </div>
</x-app-layout>
