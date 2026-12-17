<x-app-layout>
    <x-slot name="header">
        <x-back :href="route('calendars.index')" label="Calendars" />
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h2 class="font-bold text-2xl text-gray-900 tracking-tight">{{ $calendar->client->name }} · {{ $calendar->month->format('F Y') }}</h2>
                <p class="text-sm text-gray-500 mt-1">Created by: {{ $calendar->creator->name }}</p>
            </div>
            <span class="px-3 py-1 rounded text-sm {{ $label[1] }}">{{ $label[0] }}</span>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-[1600px] mx-auto sm:px-6 lg:px-8 space-y-6">
            @if (session('status'))
                <div class="p-3 rounded bg-green-50 text-green-800 text-sm">{{ session('status') }}</div>
            @endif

            @php($lastRevision = $calendar->reviews->firstWhere('action', 'revision'))
            @if ($calendar->status === App\Enums\CalendarStatus::Draft && $lastRevision)
                <div class="p-4 rounded bg-orange-50 border border-orange-200 text-sm">
                    <strong>Revision required</strong> ({{ $lastRevision->user->name }}, {{ $lastRevision->created_at->format('d M, h:i A') }}):
                    <p class="mt-1 whitespace-pre-line">{{ $lastRevision->comment }}</p>
                </div>
            @endif

            @if ($calendar->client->package && auth()->user()->role !== App\Enums\Role::Client)
                @include('calendars._package', ['package' => $calendar->client->package])
            @endif

            {{-- Actions --}}
            <div class="flex flex-wrap items-center gap-3">
                @can('update', $calendar)
                    <a href="{{ route('calendars.items.create', $calendar) }}" class="inline-flex items-center px-4 py-2 bg-brand-600 rounded-xl text-sm font-semibold text-white hover:bg-brand-700 min-h-[44px]">+ Add Post</a>
                    <a href="{{ route('calendars.import', $calendar) }}" class="inline-flex items-center px-4 py-2 border border-gray-300 rounded-md text-xs font-semibold text-gray-700 uppercase tracking-widest hover:bg-gray-50"><x-icon name="upload" class="w-4 h-4" /> Import from sheet</a>
                @endcan
                @can('submit', $calendar)
                    <form method="POST" action="{{ route('calendars.submit', $calendar) }}">
                        @csrf
                        <x-primary-button>Submit for Approval</x-primary-button>
                    </form>
                @endcan
                @can('delete', $calendar)
                    @php($postCount = $calendar->items->count())
                    <form method="POST" action="{{ route('calendars.destroy', $calendar) }}"
                        data-confirm="{{ $calendar->status === App\Enums\CalendarStatus::Draft && ! $calendar->items->contains(fn ($i) => $i->isLocked()) ? 'Delete the whole calendar?'
                            : 'Delete this '.$calendar->status->label().' calendar with '.$postCount.' post(s)? Its tasks, uploaded designs, approvals and Facebook / Instagram schedules are removed too. This cannot be undone.' }}">
                        @csrf @method('DELETE')
                        <button class="text-sm text-red-600 hover:underline">Delete calendar</button>
                    </form>
                @endcan
                @if (auth()->user()->isAdmin() && $calendar->status !== App\Enums\CalendarStatus::Draft && App\Policies\CalendarPolicy::hasPublished($calendar))
                    <span class="text-xs text-gray-500">Can't delete: a post of this calendar is already published.</span>
                @endif
            </div>

            @can('reviewItems', $calendar)
                @php($pending = $calendar->items->whereNull('client_status')->count())
                <div class="p-4 rounded bg-purple-50 border border-purple-200 text-sm">
                    <strong>Please check every row:</strong> use Approve or Revision (with a comment) in the "Customer check" column.
                    Reel video not ready yet? Use <strong>Video later</strong>: the other rows go ahead now, and you approve the Reel here once the video is uploaded.
                    The team starts on a row as soon as you approve it. Once every row is checked, the calendar moves on automatically.
                    <span class="block mt-1 font-semibold">{{ $calendar->items->count() - $pending }} / {{ $calendar->items->count() }} rows checked</span>
                </div>
            @endcan
            @can('approveLater', $calendar)
                @if ($calendar->items->where('client_status', 'later')->isNotEmpty())
                    <div class="p-4 rounded bg-purple-50 border border-purple-200 text-sm">
                        <strong>{{ $calendar->items->where('client_status', 'later')->count() }} Reel(s) wait for your video.</strong>
                        Upload the video in the "Files" column, then Approve the row so the team can start.
                    </div>
                @endif
            @endcan

            {{-- Bulk approve: the ticks in the "Customer check" column point at this form --}}
            {{-- Row filters: only the choices this calendar has; Sr. No. stays the row's number in the full calendar --}}
            @php($filterLabels = ['format' => 'Format', 'check' => 'Customer check', 'work' => 'Work', 'person' => 'Assigned to'])
            @if (collect($filterOptions)->contains(fn ($o) => count($o) > 1) || $filters)
                <form method="GET" class="flex flex-wrap items-center gap-2 text-sm" aria-label="Filter rows">
                    @foreach ($filterOptions as $key => $choices)
                        @if (count($choices) > 1 || isset($filters[$key]))
                            <select name="{{ $key }}" onchange="this.form.submit()" aria-label="{{ $filterLabels[$key] }}"
                                class="border-gray-300 rounded-xl shadow-sm focus:border-brand-500 focus:ring-brand-500 text-sm min-h-[44px] {{ isset($filters[$key]) ? 'border-brand-500 ring-1 ring-brand-500' : '' }}">
                                <option value="">{{ $filterLabels[$key] }}: all</option>
                                @foreach ($choices as $value => $label)
                                    <option value="{{ $value }}" @selected(($filters[$key] ?? null) === (string) $value)>{{ $filterLabels[$key] }}: {{ $label }}</option>
                                @endforeach
                            </select>
                        @endif
                    @endforeach
                    <noscript><button class="px-3 py-2 rounded-xl border border-gray-300">Filter</button></noscript>
                    @if ($filters)
                        <span class="text-gray-600">Showing {{ $rows->count() }} of {{ $calendar->items->count() }} rows</span>
                        <a href="{{ route('calendars.show', $calendar) }}" class="text-brand-600 hover:underline">Clear filters</a>
                    @endif
                </form>
            @endif

            @php($canAssign = auth()->user()->can('assign', $calendar))
            @php($bulkRows = auth()->user()->can('reviewItems', $calendar) ? $rows->reject(fn ($i) => $i->isLocked()) : (auth()->user()->can('approveLater', $calendar) ? $rows->where('client_status', 'later') : collect()))
            @if ($bulkRows->isNotEmpty())
                <form id="rows-bulk" method="POST" action="{{ route('calendars.items.reviewBulk', $calendar) }}" class="flex flex-wrap items-center gap-3 p-3 rounded bg-white border border-gray-200"
                      onsubmit="if (!document.querySelector('input[form=rows-bulk]:checked')) { appAlert('Tick at least one row.'); return false }">
                    @csrf
                    <label class="flex items-center gap-2 text-sm font-medium">
                        <input type="checkbox" class="rounded border-gray-300 text-brand-600"
                               onchange="document.querySelectorAll('input[form=rows-bulk][name]').forEach(b => b.checked = this.checked)">
                        Select all ({{ $bulkRows->count() }})
                    </label>
                    <x-primary-button>Approve selected</x-primary-button>
                </form>
            @endif

            {{-- Items table --}}
            {{-- Spreadsheet look: grid borders, light blue cells, centered text --}}
            <div class="relative shadow-sm overflow-x-auto border border-gray-800">
                <table class="min-w-full text-sm border-collapse bg-[#eef3fb] text-gray-900 [&_td]:border [&_td]:border-gray-400 [&_th]:border [&_th]:border-gray-800">
                    <thead class="bg-[#dfe8f7] text-center font-bold text-base">
                        <tr>
                            <th class="px-3 py-3 w-16">Sr. No.</th>
                            <th class="px-3 py-3 w-36">Date to post</th>
                            <th class="px-3 py-3 w-36">Post type</th>
                            <th class="px-3 py-3 min-w-[380px]">Creative copy for post</th>
                            <th class="px-3 py-3 min-w-[320px]">Visual brief</th>
                            <th class="px-3 py-3 min-w-[160px]">Brief about the post</th>
                            <th class="px-3 py-3 min-w-[120px]">Reference link, if any</th>
                            <th class="px-3 py-3 min-w-[140px]">Remarks</th>
                            <th class="px-3 py-3 min-w-[170px] bg-[#e0f2fe]">Files (photos/videos)</th>
                            <th class="px-3 py-3 min-w-[220px] bg-[#f3e8ff]">Customer check</th>
                            @if ($showTasks)
                                <th class="px-3 py-3 min-w-[170px] bg-[#fff4d6]">Assigned to</th>
                                <th class="px-3 py-3 min-w-[110px] bg-[#fff4d6]">Deadline</th>
                            @endif
                            @can('update', $calendar)<th class="px-3 py-3"></th>@endcan
                        </tr>
                    </thead>
                    <tbody class="text-center align-middle">
                        @forelse ($rows as $item)
                            <tr>
                                <td class="px-3 py-4 text-blue-800">{{ $srNo[$item->id] }}</td>
                                <td class="px-3 py-4">{!! $item->post_date ? e($item->post_date->format('d M l')) : '<span class="text-accent-600 font-semibold">No date</span>' !!}</td>
                                <td class="px-3 py-4">{{ $item->typeLabel() }}</td>
                                <td class="px-4 py-4 whitespace-pre-line">@if ($item->is_quick)<span class="inline-block mb-1 px-2 py-0.5 rounded-full text-xs font-semibold bg-accent-100 text-accent-600">Quick post</span><br>@endif{{ $item->creative_copy }}</td>
                                <td class="px-4 py-4 whitespace-pre-line">{{ $item->visual_brief }}</td>
                                <td class="px-3 py-4 whitespace-pre-line">{{ $item->brief }}</td>
                                <td class="px-3 py-4">
                                    @if ($item->reference_link)
                                        <a href="{{ $item->reference_link }}" target="_blank" rel="noopener noreferrer" class="text-brand-700 underline break-all">Link</a>
                                    @endif
                                </td>
                                <td class="px-3 py-4 whitespace-pre-line">{{ $item->remarks }}</td>
                                <td class="px-3 py-4 bg-[#f0f9ff] text-left text-xs">
                                    @foreach ($item->assets as $asset)
                                        <a href="{{ route('assets.download', $asset) }}" class="block truncate max-w-[160px] text-brand-700 hover:underline" title="{{ $asset->original_name }}">
                                            <x-icon :name="$asset->isVideo() ? 'film' : 'photo'" class="w-3.5 h-3.5 inline -mt-0.5" /> {{ $asset->original_name }}
                                        </a>
                                    @endforeach
                                    @if ($item->assets->count() > 3)
                                        <a href="{{ route('assets.index', ['client' => $calendar->client_id, 'item' => $item->id]) }}" class="block mt-1 text-gray-600 hover:underline">View all ({{ $item->assets->count() }})</a>
                                    @endif
                                    <form method="POST" action="{{ route('assets.store') }}" enctype="multipart/form-data" data-split-upload class="mt-2">
                                        @csrf
                                        <input type="hidden" name="client_id" value="{{ $calendar->client_id }}">
                                        <input type="hidden" name="calendar_item_id" value="{{ $item->id }}">
                                        <label class="inline-block cursor-pointer px-2 py-1 rounded border border-sky-300 text-sky-700 hover:bg-sky-50">
                                            + Upload
                                            <input type="file" name="files[]" multiple accept="image/*,video/mp4,video/quicktime" class="sr-only" onchange="this.form.requestSubmit()">
                                        </label>
                                    </form>
                                </td>
                                <td class="px-3 py-4 bg-[#faf5ff] text-left">
                                    @if ($bulkRows->contains($item))
                                        <label class="flex items-center gap-1 mb-1 text-xs text-gray-600">
                                            <input type="checkbox" name="ids[]" value="{{ $item->id }}" form="rows-bulk" class="rounded border-gray-300 text-brand-600"> Select
                                        </label>
                                    @endif
                                    @if ($item->client_status === 'later')
                                        <span class="inline-block px-2 py-0.5 rounded bg-purple-100 text-purple-800 text-xs font-semibold"><x-icon name="film" class="w-3.5 h-3.5 inline -mt-0.5" /> Video later</span>
                                        @can('approveLater', $calendar)
                                            <form method="POST" action="{{ route('calendars.items.review', [$calendar, $item]) }}" class="mt-2">
                                                @csrf
                                                <button name="action" value="approved" class="px-2 py-1 rounded bg-green-600 text-white text-xs font-semibold hover:bg-green-500"><x-icon name="tick" class="w-3.5 h-3.5 inline -mt-0.5" /> Approve</button>
                                            </form>
                                        @endcan
                                    @elseif ($item->client_status === 'approved')
                                        <span class="inline-block px-2 py-0.5 rounded bg-green-100 text-green-800 text-xs font-semibold"><x-icon name="tick" class="w-3.5 h-3.5 inline -mt-0.5" /> Approved</span>
                                    @elseif ($item->client_status === 'revision')
                                        <span class="inline-block px-2 py-0.5 rounded bg-orange-100 text-orange-800 text-xs font-semibold">Revision</span>
                                    @elseif ($item->client_comment)
                                        <span class="inline-block px-2 py-0.5 rounded bg-gray-100 text-gray-700 text-xs">Changed, please re-check</span>
                                    @endif
                                    @if ($item->client_comment)
                                        <div class="mt-1 text-xs text-gray-700 whitespace-pre-line">“{{ $item->client_comment }}”</div>
                                    @endif
                                    @if ($item->isLocked() && auth()->user()->can('reviewItems', $calendar))
                                        <div class="mt-1 text-xs text-gray-600">The team has started on it.</div>
                                    @elseif (auth()->user()->can('reviewItems', $calendar))
                                        <form method="POST" action="{{ route('calendars.items.review', [$calendar, $item]) }}" class="mt-2 space-y-1">
                                            @csrf
                                            <textarea name="comment" rows="2" placeholder="Comment (required for Revision)" class="block w-full border-gray-300 rounded text-xs">{{ $item->client_status === 'revision' ? $item->client_comment : '' }}</textarea>
                                            <div class="flex gap-1">
                                                <button name="action" value="approved" class="px-2 py-1 rounded bg-green-600 text-white text-xs font-semibold hover:bg-green-500"><x-icon name="tick" class="w-3.5 h-3.5 inline -mt-0.5" /> Approve</button>
                                                <button name="action" value="revision" class="px-2 py-1 rounded bg-orange-500 text-white text-xs font-semibold hover:bg-orange-400">Revision</button>
                                                @if ($item->isReel())
                                                    <button name="action" value="later" class="px-2 py-1 rounded bg-purple-600 text-white text-xs font-semibold hover:bg-purple-500">Video later</button>
                                                @endif
                                            </div>
                                        </form>
                                    @endif
                                </td>
                                @if ($showTasks)
                                    <td class="px-3 py-4 bg-[#fffaeb]">
                                        @if ($canAssign && ($calendar->status === App\Enums\CalendarStatus::ClientApproved || $item->client_status === 'approved'))
                                            <select name="assign[{{ $item->id }}]" form="assign-form" class="border-gray-300 rounded-xl shadow-sm focus:border-brand-500 focus:ring-brand-500 text-sm w-full">
                                                <option value="">— Member —</option>
                                                {{-- Reel => Video Editors, Post/Carousel => Graphic Designers --}}
                                                @foreach ($members->filter(fn ($m) => in_array($m->role, $item->assigneeRoles(), true)) as $m)
                                                    <option value="{{ $m->id }}" @selected($item->task?->assigned_to === $m->id)>{{ $m->name }} ({{ $m->role->label() }})</option>
                                                @endforeach
                                            </select>
                                            <x-input-error :messages="$errors->get('assign.'.$item->id)" class="mt-1" />
                                        @else
                                            {{ $item->task?->assignee->name ?? '—' }}
                                        @endif
                                    </td>
                                    <td class="px-3 py-4 bg-[#fffaeb] whitespace-nowrap {{ $item->task?->isOverdue() ? 'text-red-600 font-semibold' : '' }}">
                                        {{ $item->task?->deadline->format('d M') ?? '—' }}
                                    </td>
                                @endif
                                @can('update', $calendar)
                                    <td class="px-3 py-4 whitespace-nowrap space-x-2">
                                        @if ($item->isLocked())
                                            <span class="text-xs text-gray-500">Approved, with the team</span>
                                        @else
                                        <a href="{{ route('calendars.items.edit', [$calendar, $item]) }}" class="text-brand-600 hover:underline">Edit</a>
                                        <form method="POST" action="{{ route('calendars.items.destroy', [$calendar, $item]) }}" class="inline" data-confirm="Delete this post?">
                                            @csrf @method('DELETE')
                                            <button class="text-red-600 hover:underline">Delete</button>
                                        </form>
                                        @endif
                                    </td>
                                @endcan
                            </tr>
                        @empty
                            <tr><td colspan="11" class="px-4 py-6 text-center text-gray-500">{{ $filters ? 'No rows match these filters.' : 'No posts yet. Start with "+ Add Post".' }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            @can('assign', $calendar)
                <form id="assign-form" method="POST" action="{{ route('calendars.assign', $calendar) }}" class="flex items-center gap-3">
                    @csrf
                    <x-primary-button>Save Assignments</x-primary-button>
                    <span class="text-sm text-gray-500">Deadlines are automatic: 2 days before the posting date.</span>
                </form>
            @endcan

            {{-- Review box: Ops (Submitted) --}}
            @can('review', $calendar)
                <div class="card p-6">
                    <h3 class="font-semibold text-gray-800 mb-3">Your review</h3>
                    <form method="POST" action="{{ route('calendars.review', $calendar) }}" class="space-y-3">
                        @csrf
                        <textarea name="comment" rows="3" placeholder="Comment (required for Revision)" class="block w-full border-gray-300 rounded-xl shadow-sm focus:border-brand-500 focus:ring-brand-500">{{ old('comment') }}</textarea>
                        <x-input-error :messages="$errors->get('comment')" />
                        <div class="flex gap-3">
                            <button name="action" value="approved" class="px-4 py-2 rounded-md bg-green-600 text-white text-sm font-semibold hover:bg-green-500">Approve</button>
                            <button name="action" value="revision" class="px-4 py-2 rounded-md bg-orange-500 text-white text-sm font-semibold hover:bg-orange-400">Revision</button>
                        </div>
                    </form>
                </div>
            @endcan

            {{-- History --}}
            @if ($calendar->reviews->isNotEmpty())
                <div class="card p-6">
                    <h3 class="font-semibold text-gray-800 mb-3">History</h3>
                    <ul class="space-y-2 text-sm">
                        @foreach ($calendar->reviews as $review)
                            <li>
                                <span class="text-gray-500">{{ $review->created_at->format('d M, h:i A') }}</span> —
                                <strong>{{ $review->user->name }}</strong>
                                ({{ $review->user->role->label() }}):
                                {{ ['submitted' => 'Submitted', 'approved' => 'Approved', 'revision' => 'Requested revision'][$review->action] ?? $review->action }}
                                @if ($review->comment)<span class="block text-gray-700 whitespace-pre-line pl-4">“{{ $review->comment }}”</span>@endif
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif
        </div>
    </div>
</x-app-layout>
