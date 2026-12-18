<x-app-layout>
    @php
        $change = function (int|float $now, int|float $before) {
            $diff = $now - $before;
            return [$diff >= 0 ? '+'.$diff : (string) $diff, $diff > 0 ? 'bg-green-100 text-green-800' : ($diff < 0 ? 'bg-red-100 text-red-700' : 'bg-gray-100 text-gray-600')];
        };
        $max = max(1, collect($days)->max(fn ($d) => $d['new'] + $d['won']));
        $per = (int) max(1, ceil($max / 8)); // leads per dot, at most 8 dots high
        $height = min(160, max(72, (int) ceil($max / $per) * 16 + 24)); // chart only as tall as it needs
        $inr = fn ($n) => '₹'.number_format($n, 0, '.', ',');
    @endphp
    @php($welcome = 'Welcome back, '.\Illuminate\Support\Str::before($user->name, ' '))
    {{-- Laptop: the welcome sits on the date line at the top; phone: here (no room up there) --}}
    <x-slot name="greeting">{{ $welcome }}</x-slot>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-3">
            @if ($homeTab)
                <h2 class="sr-only">Sales dashboard</h2>
                @include('dashboard._tabs', ['tab' => 'sales'])
            @else
            <div>
                <h2 class="lg:hidden font-bold text-2xl text-gray-900 tracking-tight">{{ $welcome }}</h2>
                <p class="text-sm text-gray-500">Your sales overview for the last {{ \App\Http\Controllers\CrmDashboardController::DAYS }} days.</p>
            </div>
            @endif
            <div class="flex flex-wrap items-center gap-2">
                @if ($user->isAdmin())
                    <form method="GET" action="{{ route($route) }}">
                        @if ($homeTab)<input type="hidden" name="tab" value="sales">@endif
                        <select name="person" onchange="this.form.submit()" aria-label="Sales person" class="min-h-[44px] rounded-xl border-gray-200 text-sm">
                            <option value="">Whole team</option>
                            @foreach ($people as $p)
                                <option value="{{ $p->id }}" @selected($person === $p->id)>{{ $p->name }}</option>
                            @endforeach
                        </select>
                    </form>
                @endif
                <a href="{{ route('crm.leads.create') }}" class="px-4 min-h-[44px] rounded-xl bg-brand-600 text-white text-sm font-semibold inline-flex items-center">Add lead</a>
            </div>
        </div>
    </x-slot>

    <div class="py-6">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-5">
            @if (session('status'))
                <div class="p-3 rounded bg-green-50 text-green-800 text-sm">{{ session('status') }}</div>
            @endif
            @if ($attendance)
                @include('attendance._card', ['attendance' => $attendance])
            @endif

            {{-- Cards --}}
            <div class="grid grid-cols-2 {{ $money ? 'xl:grid-cols-4' : 'lg:grid-cols-3' }} gap-3 sm:gap-4">
                @php([$n, $b] = $cards['new'])
                @php([$label, $cls] = $change($n, $b))
                <div class="card p-4 sm:p-5">
                    <div class="flex items-center justify-between"><span class="text-sm text-gray-500">New leads</span><span class="px-2 py-0.5 rounded-md text-xs font-semibold {{ $cls }}">{{ $label }}</span></div>
                    <div class="mt-3 flex items-end justify-between gap-2"><span class="text-3xl font-bold text-gray-900">{{ $n }}</span><span class="text-xs text-gray-400">{{ $b }} the 30 days before</span></div>
                </div>
                @php([$n, $b, $rate] = $cards['won'])
                @php([$label, $cls] = $change($n, $b))
                <div class="card p-4 sm:p-5">
                    <div class="flex items-center justify-between"><span class="text-sm text-gray-500">Won</span><span class="px-2 py-0.5 rounded-md text-xs font-semibold {{ $cls }}">{{ $label }}</span></div>
                    <div class="mt-3 flex items-end justify-between gap-2"><span class="text-3xl font-bold text-gray-900">{{ $n }}</span><span class="text-xs text-gray-400">{{ $rate }}% of new leads</span></div>
                </div>
                @php([$due, $missed] = $cards['followUps'])
                <a href="{{ route('crm.follow-ups.index') }}" class="card p-4 sm:p-5 block">
                    <div class="flex items-center justify-between"><span class="text-sm text-gray-500">Follow-ups today</span>
                        @if ($missed)<span class="px-2 py-0.5 rounded-md text-xs font-semibold bg-red-100 text-red-700">{{ $missed }} missed</span>@endif
                    </div>
                    <div class="mt-3 flex items-end justify-between gap-2"><span class="text-3xl font-bold text-gray-900">{{ $due }}</span><span class="text-xs text-gray-400">still to do today</span></div>
                </a>
                @if ($money)
                    <div class="card p-4 sm:p-5">
                        <div class="flex items-center justify-between"><span class="text-sm text-gray-500">Money received</span>
                            <span class="px-2 py-0.5 rounded-md text-xs font-semibold {{ $money['now'] >= $money['before'] ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-700' }}">{{ $money['now'] >= $money['before'] ? 'Up' : 'Down' }}</span></div>
                        <div class="mt-3 flex flex-wrap items-end justify-between gap-2"><span class="text-3xl font-bold text-gray-900">{{ $inr($money['now']) }}</span><span class="text-xs text-gray-400">{{ $inr($money['before']) }} before · all clients</span></div>
                    </div>
                @endif
            </div>

            {{-- Chart --}}
            <div class="card p-5">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h3 class="font-semibold text-gray-900">Leads per day</h3>
                        <div class="mt-1 flex items-center gap-4 text-xs text-gray-500">
                            <span class="inline-flex items-center gap-1"><span class="w-2 h-2 rounded-full bg-brand-600"></span> New</span>
                            <span class="inline-flex items-center gap-1"><span class="w-2 h-2 rounded-full bg-accent-500"></span> Won</span>
                            @if ($per > 1)<span>1 dot = {{ $per }} leads</span>@endif
                        </div>
                    </div>
                </div>
                <div class="mt-4 px-3 py-2.5 rounded-xl bg-brand-50 text-brand-800 text-sm flex items-start gap-2">
                    <x-icon name="bell" class="w-4 h-4 mt-0.5 shrink-0" /> <span>{{ $tip }}</span>
                </div>
                <div class="mt-5 flex items-end gap-0.5 sm:gap-1" style="height: {{ $height }}px" role="img" aria-label="New and won leads per day">
                    @foreach ($days as $date => $d)
                        @php($isToday = $date === now()->toDateString())
                        <div class="flex-1 h-full flex flex-col-reverse items-center gap-1" title="{{ \Illuminate\Support\Carbon::parse($date)->format('d M') }}: {{ $d['new'] }} new, {{ $d['won'] }} won">
                            <span class="block w-full h-px {{ $isToday ? 'bg-brand-600' : 'bg-gray-200' }}"></span>
                            @for ($i = 0; $i < (int) ceil($d['new'] / $per); $i++)<span class="block w-2 h-2 sm:w-2.5 sm:h-2.5 rounded-full bg-brand-600"></span>@endfor
                            @for ($i = 0; $i < (int) ceil($d['won'] / $per); $i++)<span class="block w-2 h-2 sm:w-2.5 sm:h-2.5 rounded-full bg-accent-500"></span>@endfor
                            @if (! $d['new'] && ! $d['won'])<span class="block w-1 h-1 rounded-full bg-gray-200"></span>@endif
                        </div>
                    @endforeach
                </div>
                <div class="mt-2 flex justify-between text-[11px] text-gray-400">
                    @foreach (array_keys($days) as $i => $date)
                        @if ($i % 7 === 0 || $i === count($days) - 1)<span>{{ $i === count($days) - 1 ? 'Today' : \Illuminate\Support\Carbon::parse($date)->format('d M') }}</span>@endif
                    @endforeach
                </div>
            </div>

            <div class="grid grid-cols-1 xl:grid-cols-3 gap-5">
                {{-- Open leads --}}
                <div class="card xl:col-span-2 overflow-hidden">
                    <div class="px-5 pt-5 flex flex-wrap items-center justify-between gap-2">
                        <h3 class="font-semibold text-gray-900">Open leads</h3>
                        <div class="flex flex-wrap gap-1 text-sm">
                            @foreach (['all' => 'All'] + array_intersect_key(\App\Models\Lead::STATUSES, array_flip(\App\Models\Lead::OPEN)) as $key => $label)
                                <a href="{{ route($route, array_filter(['tab' => $homeTab ? 'sales' : null, 'stage' => $key === 'all' ? null : $key, 'person' => $person])) }}"
                                   class="px-2.5 py-1 rounded-lg {{ $stage === $key ? 'bg-brand-50 text-brand-700 font-semibold' : 'text-gray-500 hover:text-gray-800' }}">
                                    {{ $label }} <span class="text-xs text-gray-400">{{ $key === 'all' ? $stageCounts->sum() : ($stageCounts[$key] ?? 0) }}</span></a>
                            @endforeach
                        </div>
                    </div>
                    <div class="mt-3 overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead>
                                <tr class="text-left text-xs text-gray-500 border-b">
                                    <th class="px-5 py-2 font-medium">Lead</th>
                                    <th class="px-3 py-2 font-medium hidden 2xl:table-cell">Needs</th>
                                    <th class="px-3 py-2 font-medium whitespace-nowrap">Follow-up</th>
                                    <th class="px-3 py-2 font-medium hidden md:table-cell">Value</th>
                                    <th class="px-3 py-2 font-medium">Stage</th>
                                    @if ($user->isAdmin())<th class="px-5 py-2 font-medium hidden md:table-cell">With</th>@endif
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                @forelse ($openLeads as $lead)
                                    <tr class="hover:bg-gray-50">
                                        <td class="pl-4 pr-2 sm:px-5 py-3">
                                            <a href="{{ route('crm.leads.show', $lead) }}" class="flex items-center gap-3">
                                                <span class="hidden sm:inline-flex w-9 h-9 shrink-0 rounded-full bg-brand-50 text-brand-700 font-semibold items-center justify-center">{{ mb_strtoupper(mb_substr($lead->name, 0, 1)) }}</span>
                                                <span class="min-w-0"><span class="block font-semibold text-gray-900 truncate">{{ $lead->name }}</span>
                                                    <span class="block text-xs text-gray-500 truncate">{{ $lead->business ?: $lead->city ?: \App\Models\Lead::CHANNELS[$lead->channel] ?? '' }}</span></span>
                                            </a>
                                        </td>
                                        <td class="px-3 py-3 text-gray-600 hidden 2xl:table-cell">{{ \Illuminate\Support\Str::limit(implode(', ', (array) $lead->needs), 28) ?: '–' }}</td>
                                        <td class="px-3 py-3 whitespace-nowrap {{ $lead->next_follow_up_at?->lt(today()) ? 'text-red-700 font-semibold' : 'text-gray-600' }}">{{ $lead->next_follow_up_at?->format('d M') ?? '–' }}</td>
                                        <td class="px-3 py-3 whitespace-nowrap text-gray-900 hidden md:table-cell">{{ $lead->expected_value ? $inr($lead->expected_value) : (\Illuminate\Support\Str::before((string) $lead->budget, ' (') ?: '–') }}</td>
                                        <td class="px-3 py-3"><span class="px-2 py-0.5 rounded-md text-xs font-semibold whitespace-nowrap {{ \App\Models\Lead::STAGE_BADGES[$lead->status] }}">{{ \App\Models\Lead::STATUSES[$lead->status] }}</span></td>
                                        @if ($user->isAdmin())<td class="px-5 py-3 text-gray-600 hidden md:table-cell whitespace-nowrap">{{ $lead->assignee?->name ?? 'Not assigned' }}</td>@endif
                                    </tr>
                                @empty
                                    <tr><td colspan="6" class="px-5 py-6 text-center text-gray-500">No open leads here.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                    <div class="px-5 py-3 border-t text-right"><a href="{{ route('crm.leads.index') }}" class="text-sm font-semibold text-brand-700">All leads</a></div>
                </div>

                {{-- Today's work --}}
                <div class="card p-5">
                    <div class="flex items-center justify-between"><h3 class="font-semibold text-gray-900">Today's work</h3>
                        <a href="{{ route('crm.follow-ups.index') }}" class="text-sm font-semibold text-brand-700">See all</a></div>
                    <div class="mt-3 divide-y">
                        @foreach ($tasks as [$title, $count, $url, $clear])
                            <a href="{{ $url }}" class="py-3 flex items-center justify-between gap-3">
                                <span class="flex items-center gap-2.5 text-gray-900">
                                    <span class="w-5 h-5 rounded-full inline-flex items-center justify-center {{ $clear ? 'bg-green-100 text-green-700' : 'border-2 border-gray-300' }}">@if ($clear)<x-icon name="tick" class="w-3 h-3" />@endif</span>
                                    {{ $title }}</span>
                                <span class="px-2 py-0.5 rounded-md border border-gray-200 text-xs text-gray-600 whitespace-nowrap">{{ $count }}</span>
                            </a>
                        @endforeach
                    </div>
                </div>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-5">
                {{-- Recent activity --}}
                <div class="card p-5">
                    <h3 class="font-semibold text-gray-900">Recent activity</h3>
                    <ul class="mt-3 space-y-3">
                        @forelse ($activity as $a)
                            <li class="flex items-start gap-2.5 text-sm">
                                <span class="mt-1.5 w-2 h-2 shrink-0 rounded-full {{ in_array($a->type, ['created', 'converted'], true) ? 'bg-brand-600' : 'bg-accent-500' }}"></span>
                                <a href="{{ $a->lead ? route('crm.leads.show', $a->lead) : '#' }}" class="flex-1 min-w-0">
                                    <span class="block text-gray-900 truncate">{{ $a->lead?->name }} · {{ \Illuminate\Support\Str::limit($a->body ?: ucfirst(str_replace('_', ' ', $a->type)), 60) }}</span>
                                    <span class="block text-xs text-gray-400">{{ $a->user?->name ?? 'System' }} · {{ $a->created_at->diffForHumans() }}</span>
                                </a>
                            </li>
                        @empty
                            <li class="text-sm text-gray-500">Nothing yet.</li>
                        @endforelse
                    </ul>
                </div>

                {{-- Next 7 days --}}
                <div class="card p-5">
                    <div class="flex items-center justify-between"><h3 class="font-semibold text-gray-900">Next 7 days</h3>
                        <a href="{{ route('crm.follow-ups.index') }}" class="text-sm font-semibold text-brand-700">See all</a></div>
                    <div class="mt-3 space-y-4">
                        @forelse ($upcoming as $f)
                            @php($left = (int) today()->diffInDays($f->due_at->copy()->startOfDay()))
                            <a href="{{ route('crm.leads.show', $f->lead) }}" class="block">
                                <div class="flex items-center justify-between gap-2">
                                    <span class="font-medium text-gray-900 truncate">{{ $f->lead->name }}</span>
                                    <span class="px-2 py-0.5 rounded-md text-xs font-semibold whitespace-nowrap {{ $left <= 2 ? 'bg-amber-100 text-amber-800' : 'bg-brand-50 text-brand-700' }}">{{ $left === 1 ? 'Tomorrow' : $left.' days left' }}</span>
                                </div>
                                <div class="text-xs text-gray-500">{{ \App\Models\LeadFollowUp::TYPES[$f->type] ?? '' }} · {{ $f->due_at->format('d M, h:i a') }}</div>
                                <div class="mt-1.5 h-1.5 rounded-full bg-gray-100"><div class="h-1.5 rounded-full {{ $left <= 2 ? 'bg-accent-500' : 'bg-brand-600' }}" style="width: {{ max(10, 100 - $left * 13) }}%"></div></div>
                            </a>
                        @empty
                            <p class="text-sm text-gray-500">No follow-ups in the next 7 days.</p>
                        @endforelse
                    </div>
                </div>

                {{-- Lead sources --}}
                <div class="card p-5 bg-brand-50/40">
                    <h3 class="font-semibold text-gray-900">Where leads come from</h3>
                    <p class="text-xs text-gray-500">Last {{ \App\Http\Controllers\CrmDashboardController::DAYS }} days</p>
                    @php($top = max(1, $sources->max('leads')))
                    <div class="mt-4 space-y-3">
                        @forelse ($sources as $s)
                            <div>
                                <div class="flex items-center justify-between text-sm"><span class="text-gray-900">{{ $s['label'] }}</span>
                                    <span class="text-gray-500">{{ $s['leads'] }} leads · <span class="text-gray-900 font-semibold">{{ $s['won'] }} won</span></span></div>
                                <div class="mt-1 h-2 rounded-full bg-gray-100 overflow-hidden flex">
                                    <div class="h-2 bg-brand-600" style="width: {{ round($s['leads'] * 100 / $top) }}%"></div>
                                </div>
                            </div>
                        @empty
                            <p class="text-sm text-gray-500">No leads in these days.</p>
                        @endforelse
                    </div>
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
