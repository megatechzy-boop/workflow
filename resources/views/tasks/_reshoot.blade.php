{{-- Under "Files for this post": ask the Customer for a new video, or the open request. Expects $task, $reshoot (open one or null) --}}
@if ($reshoot)
    <div class="mt-4 p-4 rounded-xl bg-amber-50 text-amber-800 text-sm">
        <div class="font-semibold">Waiting for the client's new video</div>
        <p class="mt-1">{{ $reshoot->why() }}</p>
        <p class="mt-1 text-xs">Asked on {{ $reshoot->created_at->format('d M, h:i a') }}. The deadline moves when the new video comes.</p>
        @if ($task->assigned_to === auth()->id() || auth()->user()->isAdmin())
            <form method="POST" action="{{ route('tasks.reshoot.destroy', $task) }}" data-confirm="Cancel the reshoot request? The client will be told that no new video is needed." class="mt-3">
                @csrf @method('DELETE')
                <x-secondary-button type="submit">Cancel request</x-secondary-button>
            </form>
        @endif
    </div>
@elseif ($task->canAskReshoot(auth()->user()))
    <details class="mt-4 rounded-xl border border-gray-200" @if ($errors->hasAny(['reason', 'note'])) open @endif>
        <summary class="px-4 py-3 min-h-[44px] flex items-center justify-between gap-3 cursor-pointer text-sm font-semibold text-gray-900"><span>Problem with the video? Ask for reshoot</span> <x-icon name="chevron-right" class="w-4 h-4 shrink-0" /></summary>
        <form method="POST" action="{{ route('tasks.reshoot.store', $task) }}" class="px-4 pb-4 space-y-3">
            @csrf
            <div>
                <x-input-label for="reshoot-reason" value="What is wrong?" />
                <select id="reshoot-reason" name="reason" required class="mt-1 w-full min-h-[44px] border-gray-300 rounded-xl text-sm">
                    <option value="">Pick a reason</option>
                    @foreach (App\Models\Reshoot::REASONS as $key => $label)
                        <option value="{{ $key }}" @selected(old('reason') === $key)>{{ $label }}</option>
                    @endforeach
                </select>
                <x-input-error :messages="$errors->get('reason')" class="mt-1" />
            </div>
            <div>
                <x-input-label for="reshoot-note" value="Message to the client" />
                <textarea id="reshoot-note" name="note" rows="3" required minlength="5" maxlength="300" placeholder="No voice after 0:15. Please shoot again in a quiet room."
                    class="mt-1 w-full border-gray-300 rounded-xl text-sm">{{ old('note') }}</textarea>
                <x-input-error :messages="$errors->get('note')" class="mt-1" />
                <p class="mt-1 text-xs text-gray-500">The client reads this as it is, in the app and on WhatsApp.</p>
            </div>
            <x-primary-button>Send to client</x-primary-button>
        </form>
    </details>
@endif
