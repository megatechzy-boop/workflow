<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="font-bold text-2xl text-gray-900 tracking-tight">Email</h2>
            <a href="{{ route('crm.email.create') }}" class="px-4 min-h-[44px] rounded-xl bg-brand-600 text-white text-sm font-semibold inline-flex items-center gap-2">
                <x-icon name="mail" class="w-4 h-4" /> New email</a>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4">
            @include('crm.email._notice')

            <form method="GET" class="flex gap-2">
                <x-text-input name="q" :value="$search" placeholder="Search name, email or subject" class="flex-1" aria-label="Search" />
                <button class="px-4 min-h-[44px] rounded-xl border border-gray-300 bg-white text-sm font-medium text-gray-700 hover:bg-gray-50">Search</button>
            </form>
            <p class="text-sm text-gray-600">The shared {{ config('services.sales_mail.username') ?: 'sales@' }} inbox. New mail comes in every 2 minutes.</p>

            <div class="card divide-y divide-gray-100">
                @forelse ($conversations as $mail)
                    @php($n = $unread[$mail->contact_email] ?? 0)
                    <a href="{{ route('crm.email.show', ['address' => $mail->contact_email]) }}" class="flex items-start gap-3 p-3 sm:p-4 hover:bg-gray-50">
                        <span class="mt-1.5 w-2 h-2 rounded-full shrink-0 {{ $n ? 'bg-brand-600' : 'bg-transparent' }}" aria-hidden="true"></span>
                        <div class="flex-1 min-w-0">
                            <div class="flex items-baseline justify-between gap-2">
                                <p class="truncate {{ $n ? 'font-bold text-gray-900' : 'font-medium text-gray-800' }}">
                                    {{ $mail->contact_name ?: $mail->lead?->name ?: $mail->contact_email }}
                                    @if ($mail->lead)<span class="ml-1 px-1.5 py-0.5 rounded bg-brand-50 text-brand-700 text-xs font-semibold">Lead</span>@endif
                                    @if ($n)<span class="ml-1 text-xs text-brand-700 font-semibold">{{ $n }} new</span>@endif
                                </p>
                                <span class="text-xs text-gray-500 shrink-0">{{ $mail->sent_at->isToday() ? $mail->sent_at->format('h:i a') : $mail->sent_at->format('d M') }}</span>
                            </div>
                            <p class="text-sm text-gray-800 truncate">{{ $mail->subject ?: '(no subject)' }}</p>
                            <p class="text-xs text-gray-500 truncate">
                                @if ($mail->direction === 'out')<span class="font-medium">{{ $mail->user?->name ?? 'Team' }}:</span>@endif
                                {{ \Illuminate\Support\Str::limit(preg_replace('/\s+/', ' ', $mail->body), 120) }}</p>
                        </div>
                    </a>
                @empty
                    <p class="p-6 text-sm text-gray-500 text-center">{{ $search ? 'No email matches.' : 'No email yet.' }}</p>
                @endforelse
            </div>
            {{ $conversations->links() }}
        </div>
    </div>
</x-app-layout>
