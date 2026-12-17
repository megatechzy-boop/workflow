{{-- Customer's Home: what is left for them, each with its button (DashboardController::customerTodo) --}}
@php
    $title = fn ($item) => ($item->post_date?->format('d M') ?? 'No date').' · '.$item->typeLabel()
        .(($topic = trim((string) ($item->creative_copy ?: $item->brief))) !== '' ? ' · '.\Illuminate\Support\Str::limit($topic, 40) : '');
    $empty = $video->isEmpty() && $upcoming->isEmpty() && $calendars->isEmpty() && $review->isEmpty();
@endphp

<section class="card overflow-hidden">
    <div class="px-4 py-3 border-b border-gray-100">
        <h3 class="font-semibold text-gray-900">Your to-do</h3>
        <p class="text-xs text-gray-500 mt-0.5">Photos and videos for a post go here, with that post: the team gets them straight away.</p>
    </div>

    @if ($empty)
        <p class="px-4 py-6 text-center text-sm text-gray-500">Nothing waiting for you right now.</p>
    @endif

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
                <div class="text-sm text-gray-500">{{ $calendar->open_rows }} post(s) to check.</div>
            </div>
            <a href="{{ route('calendars.show', $calendar) }}" class="shrink-0 px-4 min-h-[44px] inline-flex items-center rounded-xl bg-brand-600 text-white text-sm font-semibold">Check calendar</a>
        </div>
    @endforeach

    @foreach ($video as $item)
        <div class="px-4 py-3 border-b border-gray-100 bg-amber-50">
            <div class="font-medium text-gray-900 line-clamp-2">{{ $title($item) }}</div>
            <div class="text-sm text-amber-800">
                Video needed.
                @if ($item->assets->isNotEmpty())
                    {{ $item->assets->count() }} file(s) sent. Approve once all are there, then the team starts.
                @else
                    Upload it, then approve.
                @endif
            </div>
            <div class="flex flex-wrap items-center gap-2 mt-2">
                <form method="POST" action="{{ route('assets.store') }}" enctype="multipart/form-data" data-split-upload>
                    @csrf
                    <input type="hidden" name="client_id" value="{{ $item->calendar->client_id }}">
                    <input type="hidden" name="calendar_item_id" value="{{ $item->id }}">
                    <label class="cursor-pointer px-4 min-h-[44px] inline-flex items-center gap-1 rounded-xl bg-brand-600 text-white text-sm font-semibold">
                        <x-icon name="film" class="w-4 h-4" /> Upload video
                        <input type="file" name="files[]" multiple accept="video/mp4,video/quicktime,image/*" class="sr-only" onchange="this.form.requestSubmit()">
                    </label>
                </form>
                @if ($item->assets->isNotEmpty())
                    <form method="POST" action="{{ route('calendars.items.review', [$item->calendar, $item]) }}">
                        @csrf
                        <input type="hidden" name="action" value="approved">
                        <button class="px-4 min-h-[44px] rounded-xl border border-brand-600 text-brand-700 text-sm font-semibold">Approve</button>
                    </form>
                @endif
            </div>
        </div>
    @endforeach

    @if ($upcoming->isNotEmpty())
        <div class="px-4 pt-3 pb-1 text-xs font-semibold uppercase text-gray-500">Next 15 days · add photos / videos for a post</div>
        @foreach ($upcoming as $item)
            <div class="flex items-center gap-3 px-4 py-3 border-b border-gray-100 last:border-0">
                <div class="flex-1 min-w-0">
                    <div class="font-medium text-gray-900 line-clamp-2">{{ $title($item) }}</div>
                    @if ($item->assets->isNotEmpty())
                        <div class="text-sm text-gray-500">{{ $item->assets->count() }} file(s) sent</div>
                    @endif
                </div>
                <form method="POST" action="{{ route('assets.store') }}" enctype="multipart/form-data" data-split-upload class="shrink-0">
                    @csrf
                    <input type="hidden" name="client_id" value="{{ $item->calendar->client_id }}">
                    <input type="hidden" name="calendar_item_id" value="{{ $item->id }}">
                    <label class="cursor-pointer px-4 min-h-[44px] inline-flex items-center rounded-xl border border-gray-300 text-sm font-semibold text-gray-700">
                        + Add files
                        <input type="file" name="files[]" multiple accept="image/*,video/mp4,video/quicktime" class="sr-only" onchange="this.form.requestSubmit()">
                    </label>
                </form>
            </div>
        @endforeach
    @endif
</section>
