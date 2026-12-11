{{-- "Send reminder": the follow-up reminder template on WhatsApp, for a follow-up still ahead --}}
@if (App\Support\WhatsApp::ready() && ! $followUp->done_at && $followUp->due_at->isFuture())
    <form method="POST" action="{{ route('crm.follow-ups.whatsapp', $followUp) }}">
        @csrf
        <button data-confirm="Send {{ $followUp->lead->name }} a WhatsApp reminder of this {{ strtolower(App\Models\LeadFollowUp::TYPES[$followUp->type]) }} on {{ $followUp->due_at->format('d M, h:i a') }}?"
            class="px-3 min-h-[44px] rounded-xl bg-green-50 text-green-800 text-sm font-semibold inline-flex items-center gap-1">
            <x-icon name="chat" class="w-4 h-4" /> Send reminder</button>
    </form>
@endif
