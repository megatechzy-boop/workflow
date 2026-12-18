@props(['id', 'name'])
{{-- Select mode (x-select-files): the whole tile is one tap target over the picture, the video and the buttons --}}
<label x-show="on" x-cloak class="absolute inset-0 z-10 cursor-pointer">
    <input type="checkbox" value="{{ $id }}" x-model="ids" aria-label="Select {{ $name }}" class="absolute top-2 left-2 w-6 h-6 rounded-md border-gray-400 shadow text-brand-600 focus:ring-brand-500">
</label>
