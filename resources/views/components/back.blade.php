{{-- "← Label" above a page title. Goes back to the page it was opened from (resources/js/app.js, [data-back]);
     opened from a link outside the app, a push or after a save: to $href. --}}
@props(['href', 'label' => 'Back'])

<div class="mb-1">
    <a href="{{ $href }}" data-back class="inline-flex items-center gap-1 min-h-[32px] text-sm font-medium text-brand-700 hover:underline">
        <x-icon name="arrow-left" class="w-4 h-4" /> {{ $label }}
    </a>
</div>
