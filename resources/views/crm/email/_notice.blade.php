@if (session('status'))
    <div class="p-3 rounded bg-green-50 text-green-800 text-sm">{{ session('status') }}</div>
@endif
@if ($errors->any())
    <div class="p-3 rounded bg-red-50 text-red-700 text-sm">{{ $errors->first() }}</div>
@endif
@unless ($ready)
    <div class="p-3 rounded bg-amber-50 text-amber-800 text-sm">The sales@ mailbox is not connected yet: SALES_MAIL_USERNAME and SALES_MAIL_PASSWORD go in the server .env.</div>
@endunless
