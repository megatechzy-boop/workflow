@php($item = $task->item)
<x-app-layout>
    <x-slot name="header">
        <x-back :href="route('tasks.index')" label="Tasks" />
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h2 class="font-bold text-2xl text-gray-900 tracking-tight">{{ $item->calendar->client->name }} · {{ $item->post_date->format('d M l') }}</h2>
                <p class="text-sm text-gray-500 mt-1">{{ $item->typeLabel() }} · Member: {{ $task->assignee->name }}</p>
            </div>
            <div class="text-right {{ $task->isOverdue() ? 'text-red-600' : 'text-gray-700' }}">
                <div class="text-xs uppercase">Deadline</div>
                <div class="font-semibold">{{ $task->deadline->format('d M, D') }} {{ $task->isOverdue() ? '(Late)' : '' }}</div>
                @if ($task->waiting_since)<div class="text-xs font-semibold text-amber-800">Waiting for client</div>@endif
            </div>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-5xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @if (session('status'))
                <div class="p-3 rounded bg-green-50 text-green-800 text-sm">{{ session('status') }}</div>
            @endif

            {{-- Brief (calendar se) --}}
            <div class="card p-6 grid md:grid-cols-2 gap-6 text-sm">
                @foreach (['creative_copy' => 'Creative copy', 'visual_brief' => 'Visual brief', 'brief' => 'Brief about the post', 'remarks' => 'Remarks'] as $field => $label)
                    @if ($item->$field)
                        <div>
                            <div class="font-semibold text-gray-800 mb-1">{{ $label }}</div>
                            <div class="whitespace-pre-line text-gray-700">{{ $item->$field }}</div>
                        </div>
                    @endif
                @endforeach
                @if ($item->reference_link)
                    <div><div class="font-semibold text-gray-800 mb-1">Reference</div><a href="{{ $item->reference_link }}" target="_blank" rel="noopener noreferrer" class="text-brand-600 underline break-all">{{ $item->reference_link }}</a></div>
                @endif
            </div>

            {{-- Files the Customer / team attached to this calendar row: watch, download, edit, then upload below --}}
            @if ($item->assets->isNotEmpty())
                <div class="card p-6">
                    <h3 class="font-semibold text-lg text-gray-800">Files for this post ({{ $item->assets->count() }})</h3>
                    <p class="text-sm text-gray-500 mb-4">Download, edit, then upload the final file below.</p>
                    <div class="grid grid-cols-2 sm:grid-cols-3 gap-4">
                        @foreach ($item->assets as $asset)
                            <div class="rounded-lg border border-gray-200 overflow-hidden flex flex-col">
                                <div class="aspect-square bg-gray-100 flex items-center justify-center">
                                    @if ($asset->isImage())
                                        <img src="{{ route('assets.show', $asset) }}" alt="{{ $asset->original_name }}" loading="lazy" class="w-full h-full object-cover">
                                    @else
                                        <x-video-tile :src="route('assets.show', $asset)" :thumb="$asset->thumb_path ? route('assets.thumb', $asset) : null"
                                            :save="route('assets.thumb.store', $asset)" :name="$asset->original_name" />
                                    @endif
                                </div>
                                <div class="p-2 text-xs space-y-1">
                                    <div class="font-medium text-gray-800 truncate" title="{{ $asset->original_name }}">{{ $asset->original_name }}</div>
                                    <div class="text-gray-500">{{ $asset->sizeLabel() }} · {{ $asset->uploader->name }} · {{ $asset->created_at->format('d M') }}</div>
                                    @if (in_array($asset->id, $oldAssets))<span class="inline-block px-2 py-0.5 rounded-md bg-gray-100 text-gray-700 font-semibold">Old</span>@endif
                                    <a href="{{ route('assets.download', $asset) }}" class="inline-flex items-center gap-1 text-brand-600 font-semibold hover:underline"><x-icon name="download" class="w-4 h-4" /> Download</a>
                                </div>
                            </div>
                        @endforeach
                    </div>
                    @include('tasks._reshoot')
                </div>
            @endif

            {{-- One upload per format (Post / Carousel / Reel) for all its platforms --}}
            {{-- Only formats relevant to the viewer's role (Designer: Post/Carousel, Editor: Reel) --}}
            @foreach ($item->formatsFor(auth()->user()->role) as $format)
                @php($postType = $format->value)
                @php($content = $task->contents->first(fn ($c) => $c->type() === $format))
                <div class="card p-6">
                    <div class="flex items-center justify-between mb-4">
                        <h3 class="font-semibold text-lg text-gray-800">{{ $item->formatLabel($format) }}</h3>
                        @if ($content)
                            <span class="px-2 py-1 rounded text-xs {{ $content->status->color() }}">{{ $content->status->label() }} · V{{ $content->current_version }}</span>
                        @endif
                    </div>

                    @if ($content)
                        <p class="text-sm text-gray-600">Approver: {{ $content->approver->name }}</p>
                        <a href="{{ route('contents.show', $content) }}" class="inline-block mt-3 text-brand-600 hover:underline">Open content <x-icon name="chevron-right" class="w-4 h-4 inline -mt-0.5" /></a>
                    @elseif (auth()->user()->can('upload', [App\Models\Content::class, $task]))
                        <form method="POST" action="{{ route('tasks.contents.store', $task) }}" enctype="multipart/form-data" class="space-y-4">
                            @csrf
                            <input type="hidden" name="post_type" value="{{ $postType }}">
                            @include('contents._upload-fields', ['type' => $format])
                            <x-input-error :messages="$errors->get('post_type')" class="mt-2" />
                            <x-input-error :messages="$errors->get('approver_id')" class="mt-2" />
                            <p class="text-xs text-gray-500">Goes to the Social Media Manager for review. Caption and hashtags are added by the SMM.</p>
                            <x-primary-button>Upload &amp; Submit</x-primary-button>
                        </form>
                    @else
                        <p class="text-sm text-gray-500">Not uploaded yet.</p>
                    @endif
                </div>
            @endforeach
        </div>
    </div>
</x-app-layout>
