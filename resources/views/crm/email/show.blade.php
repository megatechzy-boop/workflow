<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="min-w-0">
                <a href="{{ route('crm.email.index') }}" class="text-sm text-brand-700 hover:underline inline-flex items-center gap-1"><x-icon name="arrow-left" class="w-4 h-4" /> Email</a>
                <h2 class="font-bold text-2xl text-gray-900 tracking-tight truncate">{{ $name ?: $address }}</h2>
                @if ($name)<p class="text-sm text-gray-500 break-all">{{ $address }}</p>@endif
            </div>
            @if ($lead)
                <a href="{{ route('crm.leads.show', $lead) }}" class="px-4 min-h-[44px] rounded-xl bg-brand-50 text-brand-800 text-sm font-semibold inline-flex items-center gap-2">
                    <x-icon name="user" class="w-4 h-4" /> Lead: {{ $lead->name }}</a>
            @endif
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4">
            @include('crm.email._notice')

            @forelse ($mails as $mail)
                <article class="card p-4 space-y-2 {{ $mail->direction === 'out' ? 'border-l-4 border-l-brand-500' : '' }}">
                    <header class="flex flex-wrap items-baseline justify-between gap-2">
                        <p class="text-sm font-semibold text-gray-900">
                            @if ($mail->direction === 'out')
                                Sent by {{ $mail->user?->name ?? 'Team' }}
                            @else
                                {{ $mail->contact_name ?: $mail->from_email }}
                            @endif
                        </p>
                        <time class="text-xs text-gray-500">{{ $mail->sent_at->format('d M Y, h:i a') }}</time>
                    </header>
                    <p class="text-sm font-medium text-gray-800">{{ $mail->subject ?: '(no subject)' }}</p>
                    @if (count($mail->cc ?? []))<p class="text-xs text-gray-500">Cc: {{ implode(', ', $mail->cc) }}</p>@endif
                    <div class="text-sm text-gray-800 whitespace-pre-line break-words">{{ $mail->body }}</div>
                    @if ($mail->attachments)
                        <ul class="flex flex-wrap gap-2 pt-1">
                            @foreach ($mail->attachments as $i => $file)
                                <li>
                                    @if ($file['path'])
                                        <a href="{{ route('crm.email.file', [$mail, $i]) }}" class="px-3 min-h-[36px] rounded-lg border border-gray-200 text-sm inline-flex items-center gap-1.5 hover:bg-gray-50">
                                            <x-icon name="paperclip" class="w-4 h-4" /> {{ $file['name'] }} <span class="text-xs text-gray-500">{{ number_format($file['size'] / 1024 / 1024, 1) }} MB</span></a>
                                    @else
                                        <span class="px-3 min-h-[36px] rounded-lg border border-dashed border-gray-300 text-sm inline-flex items-center gap-1.5 text-gray-500">
                                            {{ $file['name'] }} (too big, open it in webmail)</span>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </article>
            @empty
                <p class="text-sm text-gray-500">No email with {{ $address }} yet.</p>
            @endforelse

            <h3 class="font-semibold text-gray-900 pt-2">{{ $replyTo ? 'Reply' : 'Write' }}</h3>
            @include('crm.email._compose', ['to' => $address, 'fixedTo' => true, 'replyTo' => $replyTo, 'subject' => $subject])
        </div>
    </div>
</x-app-layout>
