{{-- Check-in screen: shown until today's check-in (RequireCheckIn); then on to the page that was opened --}}
<x-guest-layout>
    <div class="text-center">
        <div class="mx-auto w-14 h-14 rounded-full bg-brand-50 text-brand-600 flex items-center justify-center">
            <x-icon name="clipboard" class="w-7 h-7" />
        </div>
        <h1 class="mt-4 font-bold text-xl text-gray-900">Good {{ now()->hour < 12 ? 'morning' : (now()->hour < 17 ? 'afternoon' : 'evening') }}, {{ \Illuminate\Support\Str::before($user->name, ' ') }}</h1>
        <p class="mt-1 text-sm text-gray-600">Check in to start your day.</p>
    </div>
    @if ($errors->any())
        <div class="mt-4 p-3 rounded bg-red-50 text-red-700 text-sm">{{ $errors->first() }}</div>
    @endif
    <div class="mt-5 [&>.card]:max-w-none [&>.card]:shadow-none">
        @include('attendance._card', ['attendance' => $attendance, 'gate' => true])
    </div>
    <form method="POST" action="{{ route('logout') }}" class="mt-3 text-center">
        @csrf
        <button class="py-2 text-sm text-gray-500 hover:underline">Log out</button>
    </form>
</x-guest-layout>
