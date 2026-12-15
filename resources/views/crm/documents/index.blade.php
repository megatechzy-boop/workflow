<x-app-layout>
    @php($isAdmin = auth()->user()->isAdmin())
    <x-slot name="header">
        <h2 class="font-bold text-2xl text-gray-900 tracking-tight">Documents</h2>
    </x-slot>

    <div class="py-8">
        <div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4">
            @if (session('status'))
                <div class="p-3 rounded bg-green-50 text-green-800 text-sm">{{ session('status') }}</div>
            @endif
            @if ($errors->any())
                <div class="p-3 rounded bg-red-50 text-red-700 text-sm">{{ $errors->first() }}</div>
            @endif

            <p class="text-sm text-gray-600">Files for the whole sales team. Open to see one, or send it to a client on WhatsApp
                (on a phone the file itself goes; on a laptop a link that opens for {{ App\Models\SalesDocument::LINK_DAYS }} days).</p>

            @if ($isAdmin)
                <form method="POST" action="{{ route('crm.documents.store') }}" enctype="multipart/form-data" data-split-upload class="card p-4 flex flex-wrap items-end gap-3">
                    @csrf
                    <div>
                        <x-input-label for="doc-folder" value="Folder" />
                        <input id="doc-folder" name="folder" list="doc-folders" required maxlength="60" value="{{ old('folder', $folder) }}" placeholder="e.g. Rate card"
                            class="mt-1 block w-56 border-gray-300 rounded-xl shadow-sm focus:border-brand-500 focus:ring-brand-500 text-sm">
                        <datalist id="doc-folders">
                            @foreach ($suggestions as $name)<option value="{{ $name }}">@endforeach
                        </datalist>
                    </div>
                    <div>
                        <x-input-label value="Files (PDF, photos, videos, Word, Excel, PPT; max {{ $maxMb }} MB each)" />
                        <input type="file" name="files[]" multiple required class="mt-1 block text-sm"
                            accept=".pdf,.jpg,.jpeg,.png,.webp,.gif,.mp4,.mov,.doc,.docx,.xls,.xlsx,.ppt,.pptx">
                    </div>
                    <x-primary-button>Upload</x-primary-button>
                    <p class="text-xs text-gray-500 w-full">The file name becomes the title; change it with Edit.</p>
                </form>
            @endif

            @if ($folders->isNotEmpty())
                <div class="flex flex-wrap gap-1 p-1 rounded-xl bg-gray-100 w-fit text-sm" role="tablist" aria-label="Folder">
                    <a href="{{ route('crm.documents.index') }}" role="tab" aria-selected="{{ $folder ? 'false' : 'true' }}"
                        class="px-4 min-h-[40px] inline-flex items-center gap-1 rounded-lg font-semibold {{ $folder ? 'text-gray-600' : 'bg-white shadow-sm text-gray-900' }}">
                        All <span class="text-gray-500 font-normal">{{ $folders->sum() }}</span></a>
                    @foreach ($folders as $name => $count)
                        <a href="{{ route('crm.documents.index', ['folder' => $name]) }}" role="tab" aria-selected="{{ $folder === $name ? 'true' : 'false' }}"
                            class="px-4 min-h-[40px] inline-flex items-center gap-1 rounded-lg font-semibold {{ $folder === $name ? 'bg-white shadow-sm text-gray-900' : 'text-gray-600' }}">
                            {{ $name }} <span class="text-gray-500 font-normal">{{ $count }}</span></a>
                    @endforeach
                </div>
            @endif

            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                @forelse ($documents as $doc)
                    @php($fileUrl = route('crm.documents.file', $doc))
                    <div class="card overflow-hidden flex flex-col">
                        <a href="{{ $fileUrl }}" target="_blank" rel="noopener" class="block aspect-video bg-gray-100 flex items-center justify-center" aria-label="Open {{ $doc->title }}">
                            @if ($doc->kind() === 'image')
                                <img src="{{ $fileUrl }}" alt="" loading="lazy" class="w-full h-full object-cover">
                            @else
                                <span class="flex flex-col items-center gap-1 text-gray-500">
                                    <x-icon :name="$doc->kind() === 'video' ? 'film' : 'paperclip'" class="w-8 h-8" />
                                    <span class="text-xs font-semibold uppercase">{{ $doc->extension() ?: 'file' }}</span>
                                </span>
                            @endif
                        </a>
                        <div class="p-3 flex-1 flex flex-col gap-2">
                            <div>
                                <div class="font-semibold text-gray-900 break-words">{{ $doc->title }}</div>
                                <div class="text-xs text-gray-500">{{ $doc->folder }} · {{ strtoupper($doc->extension()) }} · {{ $doc->sizeLabel() }} · {{ $doc->created_at->format('d M Y') }}</div>
                            </div>
                            <div class="mt-auto flex flex-wrap gap-2">
                                <a href="{{ $fileUrl }}" target="_blank" rel="noopener" class="px-3 min-h-[44px] rounded-xl border border-gray-200 text-sm font-semibold text-gray-700 inline-flex items-center">Open</a>
                                <a href="{{ route('crm.documents.file', [$doc, 'download' => 1]) }}" class="px-3 min-h-[44px] rounded-xl border border-gray-200 text-sm font-semibold text-gray-700 inline-flex items-center gap-1" aria-label="Download {{ $doc->title }}">
                                    <x-icon name="download" class="w-4 h-4" /> Download</a>
                                <button type="button" class="px-3 min-h-[44px] rounded-xl bg-green-50 text-green-800 text-sm font-semibold inline-flex items-center gap-1"
                                    data-share-file="{{ $fileUrl }}" data-share-name="{{ $doc->fileName() }}" data-share-type="{{ $doc->mime }}"
                                    data-share-wa="https://wa.me/?text={{ rawurlencode($doc->shareText()) }}">
                                    <x-icon name="chat" class="w-4 h-4" /> WhatsApp</button>
                            </div>
                            @if ($isAdmin)
                                <details class="text-sm">
                                    <summary class="cursor-pointer text-gray-500 min-h-[32px] inline-flex items-center">Edit</summary>
                                    <form method="POST" action="{{ route('crm.documents.update', $doc) }}" class="mt-2 space-y-2">
                                        @csrf @method('PUT')
                                        <input name="title" value="{{ $doc->title }}" required maxlength="150" aria-label="Title"
                                            class="block w-full border-gray-300 rounded-xl shadow-sm focus:border-brand-500 focus:ring-brand-500 text-sm">
                                        <input name="folder" value="{{ $doc->folder }}" list="doc-folders" required maxlength="60" aria-label="Folder"
                                            class="block w-full border-gray-300 rounded-xl shadow-sm focus:border-brand-500 focus:ring-brand-500 text-sm">
                                        <div class="flex gap-2">
                                            <button class="px-3 min-h-[40px] rounded-xl bg-brand-600 text-white text-sm font-semibold">Save</button>
                                        </div>
                                    </form>
                                    <form method="POST" action="{{ route('crm.documents.destroy', $doc) }}" class="mt-2">
                                        @csrf @method('DELETE')
                                        <button class="px-3 min-h-[40px] rounded-xl border border-red-200 text-red-700 text-sm font-semibold" data-confirm="Delete “{{ $doc->title }}”? Links already sent to clients will stop working.">Delete</button>
                                    </form>
                                </details>
                            @endif
                        </div>
                    </div>
                @empty
                    <div class="card p-6 text-sm text-gray-500 sm:col-span-2 lg:col-span-3">
                        {{ $isAdmin ? 'No documents yet. Upload the rate card, brochure or proposal above.' : 'No documents yet. The Admin adds them here.' }}
                    </div>
                @endforelse
            </div>
        </div>
    </div>
</x-app-layout>
