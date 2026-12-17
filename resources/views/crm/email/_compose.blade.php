{{-- Reply / new email from sales@ (plain text; the sender's name is added below it) --}}
<form method="POST" action="{{ route('crm.email.send') }}" enctype="multipart/form-data" class="card p-4 space-y-3">
    @csrf
    @if ($replyTo ?? null)<input type="hidden" name="reply_to" value="{{ $replyTo->id }}">@endif
    @if ($fixedTo ?? false)
        <input type="hidden" name="to" value="{{ $to }}">
    @else
        <div>
            <x-input-label for="mail-to" value="To" />
            <x-text-input id="mail-to" name="to" type="email" required maxlength="190" class="mt-1 block w-full" :value="old('to', $to)" placeholder="client@example.com" />
        </div>
    @endif
    <div>
        <x-input-label for="mail-subject" value="Subject" />
        <x-text-input id="mail-subject" name="subject" required maxlength="200" class="mt-1 block w-full" :value="old('subject', $subject ?? '')" />
    </div>
    <div>
        <x-input-label for="mail-body" value="Message" />
        <textarea id="mail-body" name="body" rows="7" required maxlength="20000" class="mt-1 block w-full border-gray-300 rounded-xl shadow-sm focus:border-brand-500 focus:ring-brand-500 text-sm">{{ old('body') }}</textarea>
        <p class="text-xs text-gray-500 mt-1">Goes from {{ config('services.sales_mail.username') ?: 'sales@' }}, signed "{{ auth()->user()->name }}, {{ config('business.name') }}".</p>
    </div>
    <div class="flex flex-wrap items-center justify-between gap-3">
        <label class="text-sm text-gray-700 inline-flex items-center gap-2">
            <x-icon name="paperclip" class="w-4 h-4" />
            <input type="file" name="files[]" multiple class="text-sm" aria-label="Attach files (max 5, 10 MB each)">
        </label>
        <x-primary-button :disabled="! $ready"><x-icon name="send" class="w-4 h-4 mr-1" /> Send</x-primary-button>
    </div>
</form>
