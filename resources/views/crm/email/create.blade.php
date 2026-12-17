<x-app-layout>
    <x-slot name="header">
        <a href="{{ route('crm.email.index') }}" class="text-sm text-brand-700 hover:underline inline-flex items-center gap-1"><x-icon name="arrow-left" class="w-4 h-4" /> Email</a>
        <h2 class="font-bold text-2xl text-gray-900 tracking-tight">New email{{ $lead ? ' to '.$lead->name : '' }}</h2>
    </x-slot>

    <div class="py-8">
        <div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4">
            @include('crm.email._notice')
            @include('crm.email._compose', ['to' => $to, 'fixedTo' => false, 'replyTo' => null, 'subject' => ''])
        </div>
    </div>
</x-app-layout>
