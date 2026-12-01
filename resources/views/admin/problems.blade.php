@php($colors = ['error' => 'bg-red-100 text-red-700', 'upload' => 'bg-amber-50 text-amber-800', 'refused' => 'bg-gray-100 text-gray-700', 'background' => 'bg-brand-50 text-brand-700'])
@php($solved = request('show') === 'solved')
<x-app-layout>
    <x-slot name="header">
        <h2 class="font-bold text-2xl text-gray-900 tracking-tight">Problem log</h2>
    </x-slot>

    <div class="py-8">
        <div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4">
            @if (session('status'))
                <div class="p-3 rounded bg-green-50 text-green-800 text-sm">{{ session('status') }}</div>
            @endif
            <p class="text-sm text-gray-600">What went wrong, for whom and where. The same problem of one person is one line. Lines older than {{ App\Support\ProblemLog::KEEP_DAYS }} days are removed.</p>

            <div class="flex flex-wrap gap-2 text-sm">
                @foreach (['' => 'All'] + App\Models\Problem::KINDS as $value => $label)
                    <a href="{{ route('admin.problems.index', array_filter(['kind' => $value] + request()->only('user', 'from', 'to', 'show'))) }}"
                       class="px-3 py-1.5 rounded-full {{ (string) request('kind') === $value ? 'bg-brand-600 text-white' : 'bg-white border border-gray-200' }}">{{ $label }} ({{ $value === '' ? $counts->sum() : ($counts[$value] ?? 0) }})</a>
                @endforeach
            </div>

            <form method="GET" class="card p-3 flex flex-wrap items-end gap-3 text-sm">
                @if (request('kind'))<input type="hidden" name="kind" value="{{ request('kind') }}">@endif
                <label class="flex-1 min-w-[9rem]"><span class="block text-xs text-gray-500 mb-1">User</span>
                    <select name="user" class="w-full border-gray-300 rounded-xl text-sm">
                        <option value="">Everyone</option>
                        @foreach ($users as $user)
                            <option value="{{ $user->id }}" @selected(request('user') == $user->id)>{{ $user->name }}</option>
                        @endforeach
                    </select></label>
                <label><span class="block text-xs text-gray-500 mb-1">From</span><input type="date" name="from" value="{{ request('from') }}" class="border-gray-300 rounded-xl text-sm"></label>
                <label><span class="block text-xs text-gray-500 mb-1">To</span><input type="date" name="to" value="{{ request('to') }}" class="border-gray-300 rounded-xl text-sm"></label>
                <label><span class="block text-xs text-gray-500 mb-1">Show</span>
                    <select name="show" class="border-gray-300 rounded-xl text-sm"><option value="open">Open</option><option value="solved" @selected($solved)>Solved</option></select></label>
                <button class="px-4 py-2 min-h-[44px] rounded-xl bg-brand-600 text-white font-semibold">Filter</button>
            </form>

            <div class="card divide-y">
                @forelse ($problems as $problem)
                    <div class="p-4 flex flex-wrap items-start gap-3">
                        <div class="flex-1 min-w-[14rem] space-y-1">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="px-2 py-0.5 rounded-full text-xs {{ $colors[$problem->kind] ?? '' }}">{{ App\Models\Problem::KINDS[$problem->kind] ?? $problem->kind }}</span>
                                <span class="font-semibold text-gray-900">{{ $problem->title }}</span>
                                @if ($problem->times > 1)<span class="px-2 py-0.5 rounded-full bg-gray-100 text-gray-700 text-xs">{{ $problem->times }} times</span>@endif
                            </div>
                            <div class="text-xs text-gray-500">
                                {{ $problem->last_at->format('d M, g:i a') }} · {{ $problem->user?->name ?? ($problem->kind === 'background' ? 'Automatic' : 'Not logged in') }}
                                @if ($problem->page) · <span class="break-all">{{ $problem->page }}</span>@endif
                                @if ($problem->times > 1) · first {{ $problem->first_at->format('d M, g:i a') }}@endif
                            </div>
                            @if ($problem->detail)<div class="text-xs text-gray-600 break-words">{{ $problem->detail }}</div>@endif
                        </div>
                        <form method="POST" action="{{ route('admin.problems.solve', $problem) }}">
                            @csrf
                            <button class="px-3 min-h-[44px] rounded-xl border border-gray-300 text-sm font-semibold text-gray-700">{{ $problem->solved_at ? 'Open again' : 'Solved' }}</button>
                        </form>
                    </div>
                @empty
                    <p class="p-6 text-center text-sm text-gray-500">No problems here.</p>
                @endforelse
            </div>
            {{ $problems->links() }}
        </div>
    </div>
</x-app-layout>
