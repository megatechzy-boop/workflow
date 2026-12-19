{{-- Customer's Home: what is left for them, each with its button (DashboardController::customerTodo) --}}
@php
    $title = fn ($item) => ($item->post_date?->format('d M') ?? 'No date').' · '.$item->typeLabel()
        .(($topic = trim((string) ($item->creative_copy ?: $item->brief))) !== '' ? ' · '.\Illuminate\Support\Str::limit($topic, 40) : '');
    $empty = $video->isEmpty() && $calendars->isEmpty() && $review->isEmpty() && $reshoots->isEmpty();
@endphp

<section class="card overflow-hidden">
    <div class="px-4 py-3 border-b border-gray-100">
        <h3 class="font-semibold text-gray-900">Your to-do</h3>
    </div>

    @if ($empty)
        <p class="px-4 py-6 text-center text-sm text-gray-500">Nothing waiting for you right now.</p>
    @endif

    @foreach ($reshoots as $reshoot)
        <div class="px-4 py-3 border-b border-gray-100 bg-amber-50">
            <div class="font-medium text-gray-900 line-clamp-2">{{ $title($reshoot->item) }}</div>
            <div class="text-sm font-semibold text-amber-800">Reshoot needed</div>
            <p class="text-sm text-amber-800">{{ $reshoot->why() }}</p>
            <form method="POST" action="{{ route('assets.store') }}" enctype="multipart/form-data" data-split-upload class="mt-2">
                @csrf
                <input type="hidden" name="client_id" value="{{ $reshoot->item->calendar->client_id }}">
                <input type="hidden" name="calendar_item_id" value="{{ $reshoot->calendar_item_id }}">
                <label class="cursor-pointer px-4 min-h-[44px] inline-flex items-center gap-1 rounded-xl bg-brand-600 text-white text-sm font-semibold">
                    <x-icon name="film" class="w-4 h-4" /> Upload new video
                    <input type="file" name="files[]" multiple accept="video/mp4,video/quicktime" class="sr-only" onchange="this.form.requestSubmit()">
                </label>
            </form>
        </div>
    @endforeach

    @foreach ($review as $content)
        <div class="flex items-center gap-3 px-4 py-3 border-b border-gray-100">
            <div class="flex-1 min-w-0">
                <div class="font-medium text-gray-900 line-clamp-2">{{ $title($content->task->item) }}</div>
                <div class="text-sm text-gray-500">The post is ready: approve it or ask for a change.</div>
            </div>
            <a href="{{ route('contents.show', $content) }}" class="shrink-0 px-4 min-h-[44px] inline-flex items-center rounded-xl bg-brand-600 text-white text-sm font-semibold">Review</a>
        </div>
    @endforeach

    @foreach ($calendars as $calendar)
        <div class="flex items-center gap-3 px-4 py-3 border-b border-gray-100">
            <div class="flex-1 min-w-0">
                <div class="font-medium text-gray-900 truncate">Calendar · {{ $calendar->month->format('F Y') }}</div>
                <div class="text-sm text-gray-500">{{ $calendar->open_rows }} post(s) to approve.</div>
            </div>
            <a href="{{ route('calendars.show', $calendar) }}" class="shrink-0 px-4 min-h-[44px] inline-flex items-center rounded-xl bg-brand-600 text-white text-sm font-semibold">Approve calendar</a>
        </div>
    @endforeach

    @foreach ($video as $item)
        <div class="px-4 py-3 border-b border-gray-100 bg-amber-50">
            <div class="font-medium text-gray-900 line-clamp-2">{{ $title($item) }}</div>
            <div class="text-sm text-amber-800">
                @if ($item->client_status !== 'later')
                    Have your own video for this Reel? Upload it for the editor.
                @elseif ($item->assets->isNotEmpty())
                    {{ $item->assets->count() }} file(s) sent. Approve once all are there, then the team starts.
                @else
                    Reel video needed. Upload it, then approve.
                @endif
            </div>
            <div class="flex flex-wrap items-center gap-2 mt-2">
                <form method="POST" action="{{ route('assets.store') }}" enctype="multipart/form-data" data-split-upload>
                    @csrf
                    <input type="hidden" name="client_id" value="{{ $item->calendar->client_id }}">
                    <input type="hidden" name="calendar_item_id" value="{{ $item->id }}">
                    <label class="cursor-pointer px-4 min-h-[44px] inline-flex items-center gap-1 rounded-xl bg-brand-600 text-white text-sm font-semibold">
                        <x-icon name="film" class="w-4 h-4" /> Upload reel
                        <input type="file" name="files[]" multiple accept="video/mp4,video/quicktime,image/*" class="sr-only" onchange="this.form.requestSubmit()">
                    </label>
                </form>
                @if ($item->client_status === 'later' && $item->assets->isNotEmpty())
                    <form method="POST" action="{{ route('calendars.items.review', [$item->calendar, $item]) }}">
                        @csrf
                        <input type="hidden" name="action" value="approved">
                        <button class="px-4 min-h-[44px] rounded-xl border border-brand-600 text-brand-700 text-sm font-semibold">Approve</button>
                    </form>
                @endif
            </div>
        </div>
    @endforeach

</section>
