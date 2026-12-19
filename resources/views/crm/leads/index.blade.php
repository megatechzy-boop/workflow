<x-app-layout>
    @php($isAdmin = auth()->user()->isAdmin())
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="font-bold text-2xl text-gray-900 tracking-tight">{{ $isAdmin ? 'Leads' : 'My Leads' }}</h2>
            <div class="flex flex-wrap gap-2">
                @if ($isAdmin)
                    <button type="button" x-data @click="navigator.clipboard.writeText(@js(route('enquiry.form'))); $el.textContent = 'Link copied'"
                        class="px-4 min-h-[44px] rounded-xl border border-gray-300 text-sm font-semibold text-gray-700">Copy enquiry form link</button>
                @endif
                <a href="{{ route('crm.leads.create') }}" class="px-4 min-h-[44px] rounded-xl bg-brand-600 text-white text-sm font-semibold inline-flex items-center">Add lead</a>
            </div>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4">
            @if (session('status'))
                <div class="p-3 rounded bg-green-50 text-green-800 text-sm">{{ session('status') }}</div>
            @endif

            <div class="flex gap-2 text-sm overflow-x-auto whitespace-nowrap pb-1">
                @php($tab = fn ($value) => route('crm.leads.index', array_merge(request()->except('page'), ['stage' => $value])))
                <a href="{{ $tab('open') }}" class="px-3 py-1.5 rounded-full {{ $stage === 'open' ? 'bg-brand-600 text-white' : 'bg-white border border-gray-200' }}">Open ({{ $openCount }})</a>
                @foreach (App\Models\Lead::STATUSES as $value => $label)
                    <a href="{{ $tab($value) }}" class="px-3 py-1.5 rounded-full {{ $stage === $value ? 'bg-brand-600 text-white' : 'bg-white border border-gray-200' }}">{{ $label }} ({{ $counts[$value] ?? 0 }})</a>
                @endforeach
                <a href="{{ $tab('all') }}" class="px-3 py-1.5 rounded-full {{ $stage === 'all' ? 'bg-brand-600 text-white' : 'bg-white border border-gray-200' }}">All ({{ $counts->sum() }})</a>
            </div>

            <form method="GET" class="flex flex-wrap gap-2">
                <input type="hidden" name="stage" value="{{ $stage }}">
                <input type="search" name="q" value="{{ request('q') }}" placeholder="Search name, business, phone, city"
                    class="border-gray-300 rounded-xl shadow-sm text-sm min-h-[44px] flex-1 min-w-[12rem]" aria-label="Search">
                @if ($isAdmin)
                    <select name="assignee" onchange="this.form.submit()" class="border-gray-300 rounded-xl shadow-sm text-sm min-h-[44px]" aria-label="Assigned to">
                        <option value="">Everyone</option>
                        <option value="none" @selected(request('assignee') === 'none')>Not assigned</option>
                        @foreach ($people as $person)
                            <option value="{{ $person->id }}" @selected(request('assignee') == $person->id)>{{ $person->name }}</option>
                        @endforeach
                    </select>
                @endif
                @if ($auditAds->isNotEmpty())
                    <select name="audit" onchange="this.form.submit()" class="border-gray-300 rounded-xl shadow-sm text-sm min-h-[44px]" aria-label="₹499 audit">
                        <option value="">₹499 audit: any lead</option>
                        @foreach (App\Models\AuditOrder::FILTERS as $value => $label)<option value="{{ $value }}" @selected(request('audit') === $value)>{{ $label }}</option>@endforeach
                    </select>
                @endif
                <label class="px-3 min-h-[44px] border border-gray-300 rounded-xl text-sm inline-flex items-center gap-2 bg-white">
                    <input type="checkbox" name="due" value="1" @checked(request('due')) onchange="this.form.submit()" class="rounded text-brand-600">
                    Follow-up due ({{ $dueCount }})
                </label>
                <button class="px-3 min-h-[44px] border rounded-xl text-sm inline-flex items-center gap-1"><x-icon name="search" class="w-4 h-4" /> Search</button>
            </form>

            @if (request('audit') && $auditAds->isNotEmpty())
                <div class="card p-4 text-sm">
                    <div class="font-semibold text-gray-900 mb-2">₹499 audit: which ad brings buyers</div>
                    <table class="w-full">
                        <thead><tr class="text-xs text-gray-500 text-left"><th class="font-medium py-1">Ad</th><th class="font-medium text-right">Forms</th><th class="font-medium text-right">Paid</th></tr></thead>
                        <tbody>
                            @foreach ($auditAds as $row)
                                <tr class="border-t"><td class="py-1.5">{{ App\Models\AuditOrder::adName($row->ad) }}</td><td class="text-right">{{ $row->forms }}</td><td class="text-right font-semibold">{{ $row->paid }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            <div class="card divide-y">
                @forelse ($leads as $lead)
                    @php($due = $lead->isOpen() && $lead->next_follow_up_at && $lead->next_follow_up_at->lte(now()->endOfDay()))
                    <div class="p-4 flex flex-wrap items-start gap-3">
                        <a href="{{ route('crm.leads.show', $lead) }}" class="flex-1 min-w-[12rem]">
                            <div class="font-semibold text-gray-900 flex flex-wrap items-center gap-2">
                                {{ $lead->name }}@if ($lead->business)<span class="font-normal text-gray-500">· {{ $lead->business }}</span>@endif
                                <span class="text-xs font-medium px-2 py-0.5 rounded-full {{ App\Models\Lead::STAGE_BADGES[$lead->status] }}">{{ App\Models\Lead::STATUSES[$lead->status] }}</span>
                                @if ($audit = $lead->audits->first())<span class="text-xs font-medium px-2 py-0.5 rounded-full {{ $audit->badge()[1] }}">{{ $audit->badge()[0] }}</span>@endif
                            </div>
                            <div class="text-xs text-gray-500 mt-0.5">
                                {{ App\Models\Lead::CHANNELS[$lead->channel] ?? $lead->channel }}@if ($lead->city) · {{ $lead->city }}@endif
                                · {{ $lead->created_at->format('d M') }}
                                @if ($isAdmin) · {{ $lead->assignee?->name ?? 'Not assigned' }}@endif
                            </div>
                            @if ($lead->next_follow_up_at && $lead->isOpen())
                                <div class="mt-1 text-xs font-medium {{ $due ? 'text-red-700' : 'text-gray-500' }}">
                                    Follow-up {{ $lead->next_follow_up_at->isToday() ? 'today '.$lead->next_follow_up_at->format('h:i a') : $lead->next_follow_up_at->format('d M, h:i a') }}{{ $due && ! $lead->next_follow_up_at->isToday() ? ' (missed)' : '' }}
                                </div>
                            @endif
                        </a>
                        <div class="flex items-center gap-2">
                            <a href="tel:+{{ $lead->phoneDigits() }}" class="px-3 min-h-[44px] rounded-xl border border-gray-200 text-sm font-semibold text-gray-700 inline-flex items-center gap-1" aria-label="Call {{ $lead->name }}">
                                <x-icon name="phone" class="w-4 h-4" /> Call</a>
                            <a href="{{ $lead->whatsappUrl() }}" @if (! $lead->opensInbox()) target="_blank" rel="noopener" @endif class="px-3 min-h-[44px] rounded-xl bg-green-50 text-green-800 text-sm font-semibold inline-flex items-center gap-1" aria-label="WhatsApp {{ $lead->name }}">
                                <x-icon name="chat" class="w-4 h-4" /> WhatsApp</a>
                        </div>
                    </div>
                @empty
                    <div class="px-4 py-6 text-center text-gray-500">No leads here.</div>
                @endforelse
            </div>

            {{ $leads->links() }}
        </div>
    </div>
</x-app-layout>
