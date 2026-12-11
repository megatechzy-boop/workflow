@php($clients = App\Models\Client::orderBy('name')->get(['id', 'name']))
@php($isToday = $day->isToday())
<x-app-layout>
    <x-slot name="header">
        <h2 class="font-bold text-2xl text-gray-900 tracking-tight">Daily tasks</h2>
    </x-slot>

    <div class="py-8">
        <div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4">
            @if (session('status'))
                <div class="p-3 rounded bg-green-50 text-green-800 text-sm">{{ session('status') }}</div>
            @endif
            @if ($errors->any())
                <div class="p-3 rounded bg-red-50 text-red-700 text-sm">{{ $errors->first() }}</div>
            @endif
            <p class="text-sm text-gray-600">Work that repeats every day except Sunday. It shows on the person's Home to tick; a day not ticked is Missed,
                and you get a list of missed tasks at 9:30 the next working morning.</p>

            {{-- Day --}}
            <div class="flex flex-wrap items-center gap-2">
                <a href="{{ route('admin.daily-tasks.index', ['date' => $day->copy()->subDay()->toDateString()]) }}" class="p-2 rounded-xl border border-gray-300 bg-white" aria-label="Previous day"><x-icon name="chevron-left" class="w-4 h-4" /></a>
                <form method="GET" class="flex items-center gap-2">
                    <input type="date" name="date" value="{{ $day->toDateString() }}" max="{{ today()->toDateString() }}" onchange="this.form.submit()"
                        class="border-gray-300 rounded-xl shadow-sm text-sm focus:border-brand-500 focus:ring-brand-500">
                </form>
                @unless ($isToday)
                    <a href="{{ route('admin.daily-tasks.index', ['date' => $day->copy()->addDay()->toDateString()]) }}" class="p-2 rounded-xl border border-gray-300 bg-white" aria-label="Next day"><x-icon name="chevron-right" class="w-4 h-4" /></a>
                    <a href="{{ route('admin.daily-tasks.index') }}" class="text-sm text-brand-600 hover:underline">Today</a>
                @endunless
                <span class="text-sm text-gray-500">{{ $day->format('l, d M Y') }}{{ $day->isSunday() ? ' · Sunday off' : '' }}</span>
            </div>

            @if ($members->isEmpty())
                <div class="card p-4 text-sm text-gray-500">No active Social Media Manager yet (Users).</div>
            @endif

            {{-- Each person's day --}}
            @foreach ($members as $member)
                @php($list = $rows[$member->id])
                @php($done = $list->whereNotNull('check')->count())
                <section class="card overflow-hidden">
                    <div class="px-4 py-3 border-b border-gray-100 flex flex-wrap items-center justify-between gap-2">
                        <h3 class="font-semibold text-gray-900">{{ $member->name }}</h3>
                        <div class="flex items-center gap-2 text-xs">
                            @if ($list->isNotEmpty())
                                <span class="px-2 py-0.5 rounded-full font-semibold {{ $done === $list->count() ? 'bg-green-100 text-green-800' : 'bg-gray-100 text-gray-700' }}">{{ $done }}/{{ $list->count() }} done</span>
                            @endif
                            <span class="text-gray-500">{{ $day->format('M') }}: {{ $percent[$member->id] === null ? '—' : $percent[$member->id].'%' }}</span>
                        </div>
                    </div>
                    @forelse ($list as ['task' => $task, 'check' => $check])
                        <div class="flex items-start gap-3 px-4 py-2.5 border-b border-gray-100 last:border-0 text-sm">
                            <div class="flex-1 min-w-0">
                                <div class="text-gray-900 {{ $task->trashed() ? 'line-through text-gray-400' : '' }}">{{ $task->label() }}</div>
                                @if ($task->details)<div class="text-xs text-gray-500">{{ $task->details }}</div>@endif
                                @if ($check?->note)<div class="text-xs text-gray-700 mt-0.5 break-words">Note: {{ $check->note }}</div>@endif
                            </div>
                            @if ($check)
                                <span class="shrink-0 px-2 py-0.5 rounded-full text-xs font-semibold bg-green-100 text-green-800">Done {{ $check->done_at->format('h:i A') }}</span>
                            @elseif ($isToday)
                                <span class="shrink-0 px-2 py-0.5 rounded-full text-xs font-semibold bg-yellow-100 text-yellow-800">Pending</span>
                            @else
                                <span class="shrink-0 px-2 py-0.5 rounded-full text-xs font-semibold bg-red-100 text-red-800">Missed</span>
                            @endif
                            @unless ($task->trashed())
                                <a href="{{ route('admin.daily-tasks.index', ['date' => $day->toDateString(), 'edit' => $task->id]) }}#task-form" class="shrink-0 text-xs text-brand-600 hover:underline">Edit</a>
                                <form method="POST" action="{{ route('admin.daily-tasks.destroy', $task) }}" data-confirm="Delete this daily task? Past days keep it." class="shrink-0">
                                    @csrf @method('DELETE')
                                    <button class="text-xs text-red-600 hover:underline">Delete</button>
                                </form>
                            @endunless
                        </div>
                    @empty
                        <p class="px-4 py-4 text-sm text-gray-500">{{ $day->isSunday() ? 'Sunday off.' : 'No daily tasks.' }}</p>
                    @endforelse
                </section>
            @endforeach

            @if ($members->isNotEmpty())
                {{-- Add one / edit --}}
                <section id="task-form" class="card p-4 space-y-3">
                    <h3 class="font-semibold text-gray-900">{{ $edit ? 'Edit task' : 'Add a task' }}</h3>
                    <form method="POST" action="{{ $edit ? route('admin.daily-tasks.update', $edit) : route('admin.daily-tasks.store') }}" class="grid sm:grid-cols-2 gap-3">
                        @csrf
                        @if ($edit) @method('PUT') @endif
                        <label class="text-sm">Person
                            <select name="user_id" required class="mt-1 block w-full border-gray-300 rounded-xl shadow-sm text-sm focus:border-brand-500 focus:ring-brand-500">
                                @foreach ($members as $m)<option value="{{ $m->id }}" @selected(old('user_id', $edit?->user_id) == $m->id)>{{ $m->name }}</option>@endforeach
                            </select>
                        </label>
                        <label class="text-sm">Brand (optional)
                            <select name="client_id" class="mt-1 block w-full border-gray-300 rounded-xl shadow-sm text-sm focus:border-brand-500 focus:ring-brand-500">
                                <option value="">— All / none —</option>
                                @foreach ($clients as $c)<option value="{{ $c->id }}" @selected(old('client_id', $edit?->client_id) == $c->id)>{{ $c->name }}</option>@endforeach
                            </select>
                        </label>
                        <label class="text-sm sm:col-span-2">Task
                            <input name="title" required maxlength="150" value="{{ old('title', $edit?->title) }}" placeholder="e.g. Reply to comments (Facebook + Instagram)"
                                class="mt-1 block w-full border-gray-300 rounded-xl shadow-sm text-sm focus:border-brand-500 focus:ring-brand-500">
                        </label>
                        <label class="text-sm sm:col-span-2">Details (optional)
                            <input name="details" maxlength="500" value="{{ old('details', $edit?->details) }}"
                                class="mt-1 block w-full border-gray-300 rounded-xl shadow-sm text-sm focus:border-brand-500 focus:ring-brand-500">
                        </label>
                        <div class="sm:col-span-2 flex items-center gap-3">
                            <x-primary-button>{{ $edit ? 'Save' : 'Add task' }}</x-primary-button>
                            @if ($edit)<a href="{{ route('admin.daily-tasks.index') }}" class="text-sm text-gray-600 hover:underline">Cancel</a>@endif
                        </div>
                    </form>
                </section>

                {{-- Ready list --}}
                <section class="card p-4 space-y-3" x-data="{ brands: @js($members->mapWithKeys(fn ($m) => [$m->id => $m->brands->pluck('id')])), user: '{{ $members->first()->id }}' }">
                    <h3 class="font-semibold text-gray-900">Add from the ready list</h3>
                    <form method="POST" action="{{ route('admin.daily-tasks.ready') }}" class="space-y-3">
                        @csrf
                        <label class="text-sm block">Person
                            <select name="user_id" x-model="user" class="mt-1 block w-full sm:w-72 border-gray-300 rounded-xl shadow-sm text-sm focus:border-brand-500 focus:ring-brand-500">
                                @foreach ($members as $m)<option value="{{ $m->id }}">{{ $m->name }}</option>@endforeach
                            </select>
                        </label>
                        <div class="text-sm">
                            <div class="text-gray-700 mb-1">Brands (for the "each brand" tasks; their own brands are ticked)</div>
                            <div class="flex flex-wrap gap-x-4 gap-y-1">
                                @foreach ($clients as $c)
                                    <label class="inline-flex items-center gap-1.5"><input type="checkbox" name="brands[]" value="{{ $c->id }}" :checked="(brands[user] || []).includes({{ $c->id }})" class="rounded border-gray-300 text-brand-600"> {{ $c->name }}</label>
                                @endforeach
                            </div>
                        </div>
                        <div class="grid sm:grid-cols-2 gap-1 text-sm">
                            @foreach ($ready as $i => [$title, $perBrand])
                                <label class="flex items-start gap-2"><input type="checkbox" name="ready[]" value="{{ $i }}" class="mt-0.5 rounded border-gray-300 text-brand-600">
                                    <span>{{ $title }} @if ($perBrand)<span class="text-xs text-gray-500">(each brand)</span>@endif</span></label>
                            @endforeach
                        </div>
                        <x-primary-button>Add ticked tasks</x-primary-button>
                    </form>
                </section>
            @endif
        </div>
    </div>
</x-app-layout>
