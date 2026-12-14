{{-- Who we are + the website's policy pages, under the pages open without login (the payment company checks them here) --}}
<div class="mt-8 text-center text-xs text-gray-500 space-y-2">
    <p>{{ config('business.name') }} client portal: clients approve their content and pay their bills here.</p>
    <p class="flex flex-wrap justify-center gap-x-3 gap-y-1">
        @foreach (['services/' => 'Services', 'pricing' => 'Pricing', 'contact' => 'Contact us', 'terms' => 'Terms & Conditions', 'refund-policy' => 'Refunds & Cancellations', 'privacy-policy' => 'Privacy Policy'] as $path => $label)
            <a href="https://www.megatechzy.com/{{ $path }}" class="underline" target="_blank" rel="noopener">{{ $label }}</a>
        @endforeach
    </p>
    <p>megatechzy@gmail.com · +91 70201 62163</p>
</div>
