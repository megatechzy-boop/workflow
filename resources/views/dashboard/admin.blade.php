{{-- Admin's Home (App\Support\AdminHome) --}}
<x-app-layout>
    @php($inr = fn ($n) => '₹'.number_format($n))
    <x-slot name="header">
        <h2 class="sr-only">Dashboard</h2>
        @include('dashboard._tabs', ['tab' => 'overview'])
    </x-slot>

    <div class="py-6">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-5">
            @if (session('status'))
                <div class="p-3 rounded bg-green-50 text-green-800 text-sm">{{ session('status') }}</div>
            @endif
            @include('attendance._card', ['attendance' => $attendance])

            {{-- [label, value, line under it, red?, url] --}}
            <div class="grid grid-cols-2 xl:grid-cols-4 gap-3 sm:gap-4">
                @foreach ([
                    ['Payment pending', $inr($pending), $overdue ? $overdue.' '.Str::plural('bill', $overdue).' overdue' : ($bills->count() ? $bills->count().' '.Str::plural('bill', $bills->count()).', none overdue' : 'All paid'), $overdue > 0, '#pending-bills'],
                    ['Received in '.now()->format('F'), $inr($received), 'All clients', false, route('admin.billing.index')],
                    ['Follow-ups today', $dueToday, $missed ? $missed.' missed' : 'None missed', $missed > 0, route('crm.follow-ups.index')],
                    ['Late tasks', $late, $late ? 'Past their deadline' : 'All on time', $late > 0, route('tasks.index')],
                ] as [$label, $value, $line, $red, $url])
                    <a href="{{ $url }}" class="card p-4 sm:p-5 block min-w-0 hover:bg-gray-50">
                        <div class="text-sm text-gray-500">{{ $label }}</div>
                        <div class="mt-2 text-xl sm:text-3xl font-bold text-gray-900 tabular-nums">{{ $value }}</div>
                        <div class="mt-1 text-xs {{ $red ? 'text-red-600 font-semibold' : 'text-gray-500' }}">{{ $line }}</div>
                    </a>
                @endforeach
            </div>

            <div class="grid gap-5 lg:grid-cols-2 items-start">
                <div class="space-y-5 min-w-0">
                    <section class="card overflow-hidden">
                        <h3 class="px-4 py-3 border-b border-gray-100 font-semibold text-gray-900">Needs you today</h3>
                        @forelse ($needs as [$label, $detail, $count, $tone, $url])
                            <a href="{{ $url }}" class="flex items-center gap-3 px-4 py-3 border-b border-gray-100 last:border-0 hover:bg-gray-50">
                                <div class="flex-1 min-w-0">
                                    <div class="font-medium text-gray-900">{{ $label }}</div>
                                    <div class="text-sm text-gray-500 truncate">{{ $detail }}</div>
                                </div>
                                <span class="shrink-0 px-2 py-1 rounded-full text-xs font-semibold {{ $tone }}">{{ $count }}</span>
                                <x-icon name="chevron-right" class="w-4 h-4 text-gray-400 shrink-0" />
                            </a>
                        @empty
                            <p class="px-4 py-6 text-center text-sm text-gray-500">All clear. Nothing is waiting for you.</p>
                        @endforelse
                    </section>

                    <section id="pending-bills" class="card overflow-hidden scroll-mt-20" x-data="{ all: false }">
                        <div class="px-4 py-3 border-b border-gray-100 flex items-center justify-between">
                            <h3 class="font-semibold text-gray-900">Pending bills</h3>
                            <a href="{{ route('admin.billing.index') }}" class="text-sm text-brand-600 hover:underline">Billing</a>
                        </div>
                        @forelse ($bills as $bill)
                            @php($days = $bill->due_date->lt(today()) ? (int) $bill->due_date->diffInDays(today()) : 0)
                            <a href="{{ route('admin.billing.show', $bill) }}" @if ($loop->index >= 6) x-show="all" x-cloak @endif class="block px-4 py-2.5 border-b border-gray-100 last:border-0 hover:bg-gray-50">
                                <div class="flex items-center justify-between gap-3">
                                    <span class="min-w-0 font-medium text-gray-900 truncate">{{ $bill->client->name }}</span>
                                    <span class="shrink-0 font-semibold text-gray-900 tabular-nums">{{ $inr($bill->open()) }}</span>
                                </div>
                                <div class="flex items-center justify-between gap-3 text-xs">
                                    <span class="text-gray-500">{{ $bill->number }}</span>
                                    <span class="{{ $days ? 'text-red-600 font-semibold' : 'text-gray-500' }}">{{ $days ? $days.' '.Str::plural('day', $days).' late' : 'Due '.$bill->due_date->format('d M') }}</span>
                                </div>
                            </a>
                        @empty
                            <p class="px-4 py-6 text-center text-sm text-gray-500">No payment is pending.</p>
                        @endforelse
                        @if ($bills->count() > 6)
                            <button type="button" x-show="! all" @click="all = true" class="w-full px-4 min-h-[44px] text-sm text-brand-600 hover:underline">Show {{ $bills->count() - 6 }} more</button>
                        @endif
                    </section>
                </div>

                <section class="card overflow-hidden min-w-0">
                    <div class="px-4 py-3 border-b border-gray-100 flex items-center justify-between">
                        <h3 class="font-semibold text-gray-900">Team today</h3>
                        <a href="{{ route('admin.attendance.index') }}" class="text-sm text-brand-600 hover:underline">Attendance</a>
                    </div>
                    @forelse ($team as $row)
                        <div class="flex items-center gap-3 px-4 py-2.5 border-b border-gray-100 last:border-0">
                            <div class="flex-1 min-w-0">
                                <div class="font-medium text-gray-900 truncate">{{ $row['user']->name }}</div>
                                <div class="text-xs text-gray-500">{{ $row['user']->role->label() }}@if ($row['pending']) ·
                                    <a href="{{ route('tasks.index', ['member' => $row['user']->id]) }}" class="text-brand-600 hover:underline">{{ $row['pending'] }} pending</a>@if ($row['late'])<span class="text-red-600 font-semibold">, {{ $row['late'] }} late</span>@endif
                                    @endif
                                </div>
                            </div>
                            <span class="shrink-0 px-2 py-1 rounded-full text-xs font-semibold {{ $row['state']['tone'] }}">{{ $row['state']['text'] }}</span>
                        </div>
                    @empty
                        <p class="px-4 py-6 text-center text-sm text-gray-500">No team members yet.</p>
                    @endforelse
                </section>
            </div>

            @include('dashboard._week')
            @includeWhen($brands, 'dashboard._brands', ['showBehind' => true])
        </div>
    </div>
</x-app-layout>
