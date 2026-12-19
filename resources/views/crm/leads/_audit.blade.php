{{-- ₹499 Instagram audit bought (or started) by this lead --}}
@php([$text, $colours] = $audit->badge())
<div class="card p-4 space-y-3">
    <div class="flex flex-wrap items-center gap-2">
        <span class="font-semibold text-gray-900">₹{{ $audit->amount }} Instagram audit</span>
        <span class="text-xs font-medium px-2 py-0.5 rounded-full {{ $colours }}">{{ $text }}</span>
    </div>
    <dl class="grid grid-cols-2 sm:grid-cols-3 gap-3 text-sm">
        <div><dt class="text-xs text-gray-500">Instagram</dt><dd class="break-all"><a href="https://www.instagram.com/{{ $audit->instagram }}/" target="_blank" rel="noopener" class="text-brand-600 hover:underline">{{ '@'.$audit->instagram }}</a></dd></div>
        <div><dt class="text-xs text-gray-500">Business type</dt><dd>{{ $audit->business_type }}</dd></div>
        <div><dt class="text-xs text-gray-500">Ad</dt><dd>{{ App\Models\AuditOrder::adName($audit->ad) }}</dd></div>
        @if ($audit->paid_at)
            <div><dt class="text-xs text-gray-500">Paid</dt><dd>{{ $audit->paid_at->format('d M, h:i a') }}</dd></div>
            <div><dt class="text-xs text-gray-500">Paid by</dt><dd>{{ $audit->method }}</dd></div>
            <div><dt class="text-xs text-gray-500">{{ $audit->sent_at ? 'Sent' : 'Send by' }}</dt><dd>{{ ($audit->sent_at ?? $audit->due_at)->format('d M, h:i a') }}</dd></div>
        @else
            <div><dt class="text-xs text-gray-500">Form filled</dt><dd>{{ $audit->created_at->format('d M, h:i a') }}</dd></div>
        @endif
    </dl>
    @if ($audit->paid_at && ! $audit->refunded_at)
        <div class="flex flex-wrap gap-2">
            @if ($audit->toSend())
                <form method="POST" action="{{ route('crm.audits.sent', $audit) }}">@csrf
                    <button class="px-4 min-h-[44px] rounded-xl bg-brand-600 text-white text-sm font-semibold" data-confirm="Is the audit PDF sent to {{ $audit->name }} on WhatsApp?">Audit sent</button></form>
            @endif
            @if (auth()->user()->isAdmin())
                <form method="POST" action="{{ route('crm.audits.refunded', $audit) }}">@csrf
                    <button class="px-4 min-h-[44px] rounded-xl border border-gray-300 text-sm font-semibold text-gray-700" data-confirm="Have you refunded ₹{{ $audit->amount }} in Cashfree? This only marks it here.">Mark refunded</button></form>
            @endif
        </div>
    @endif
</div>
