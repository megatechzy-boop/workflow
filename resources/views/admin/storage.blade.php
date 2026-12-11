@php($gb = fn ($bytes) => $bytes >= 1024 ** 3 ? number_format($bytes / 1024 ** 3, 2).' GB' : number_format($bytes / 1024 ** 2, 1).' MB')
@php($share = min(100, $freeBytes ? round($r2Bytes / $freeBytes * 100) : 0))
<x-app-layout>
    <x-slot name="header">
        <h2 class="font-bold text-2xl text-gray-900 tracking-tight">Storage</h2>
    </x-slot>

    <div class="py-8">
        <div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4">
            <p class="text-sm text-gray-600">Where the app's photos and videos are: this server or Cloudflare R2. Files open the same way from both.
                Sizes counted {{ $usage['at']->diffForHumans() }} · <a href="{{ route('admin.storage.index', ['refresh' => 1]) }}" class="text-brand-600 hover:underline">Refresh</a></p>

            @if ($error)
                <div class="p-3 rounded bg-red-50 text-red-700 text-sm">{{ $error }}</div>
            @endif
            @if (! $r2Ready)
                <div class="p-3 rounded bg-amber-50 text-amber-800 text-sm">R2 keys are not in the server's .env: every file stays on this server.</div>
            @elseif ($paused)
                <div class="p-3 rounded bg-amber-50 text-amber-800 text-sm">Moving files to R2 stopped after an error and tries again within {{ App\Support\StorageRules::PAUSE_MINUTES }} minutes.
                    The reason is in the <a href="{{ route('admin.problems.index') }}" class="underline">Problem log</a>.</div>
            @endif

            <div class="grid sm:grid-cols-2 gap-4">
                <div class="card p-4 space-y-2">
                    <div class="text-sm text-gray-500">Cloudflare R2</div>
                    <div class="text-2xl font-bold text-gray-900">{{ $gb($r2Bytes) }} <span class="text-base font-normal text-gray-500">of {{ $gb($freeBytes) }} free</span></div>
                    <div class="h-2 rounded-full bg-gray-100 overflow-hidden" role="progressbar" aria-valuenow="{{ $share }}" aria-valuemin="0" aria-valuemax="100" aria-label="R2 used">
                        <div class="h-full {{ $r2Bytes >= $alertBytes ? 'bg-red-500' : 'bg-brand-600' }}" style="width: {{ $share }}%"></div>
                    </div>
                    <p class="text-xs text-gray-500">
                        @if ($r2Bytes > $freeBytes)
                            {{ $gb($r2Bytes - $freeBytes) }} above the free 10 GB: about ${{ number_format(($r2Bytes - $freeBytes) / 1024 ** 3 * 0.0185, 2) }} a month.
                        @else
                            Free up to 10 GB. Admins get a bell at {{ $gb($alertBytes) }}.
                        @endif
                    </p>
                </div>
                <div class="card p-4 space-y-2">
                    <div class="text-sm text-gray-500">This server</div>
                    <div class="text-2xl font-bold text-gray-900">{{ $gb($localBytes) }} <span class="text-base font-normal text-gray-500">of photos and videos</span></div>
                    @if ($disk['free'] && $disk['total'])
                        <div class="h-2 rounded-full bg-gray-100 overflow-hidden" role="progressbar" aria-label="Server disk used">
                            <div class="h-full bg-amber-500" style="width: {{ round(($disk['total'] - $disk['free']) / $disk['total'] * 100) }}%"></div>
                        </div>
                        <p class="text-xs text-gray-500">Disk: {{ $gb($disk['free']) }} free of {{ $gb($disk['total']) }}.</p>
                    @endif
                </div>
            </div>

            <div class="card overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="text-left text-gray-500">
                        <tr><th class="p-3">Files</th><th class="p-3 text-right">Server</th><th class="p-3 text-right">R2</th></tr>
                    </thead>
                    <tbody class="divide-y">
                        @foreach ($rows as [$name, $rule, $local, $r2])
                            <tr>
                                <td class="p-3"><div class="font-medium text-gray-900">{{ $name }}</div><div class="text-xs text-gray-500">{{ $rule }}</div></td>
                                <td class="p-3 text-right tabular-nums">{{ $local }}</td>
                                <td class="p-3 text-right tabular-nums">{{ $r2 }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <div class="card p-4 space-y-3">
                <h3 class="font-semibold text-gray-900">Coming up</h3>
                <ul class="text-sm space-y-1 text-gray-700">
                    <li>{{ $waiting }} file(s) waiting to move to R2 (moved a little every minute).</li>
                    <li>{{ $oldVersions }} old version file(s) of Published posts (deleted 7 days after the post went live).</li>
                    <li>{{ $soonCount }} Customer upload(s) deleted in the next {{ App\Models\Asset::NOTICE_DAYS }} days{{ $soonCount ? ':' : '.' }}</li>
                </ul>
                @if ($soonCount)
                    <div class="divide-y border rounded-lg">
                        @foreach ($soon as $files)
                            <div class="p-3 flex flex-wrap items-center justify-between gap-2 text-sm">
                                <span class="font-medium text-gray-900">{{ $files->first()->client?->name }}</span>
                                <span class="text-gray-600">{{ $files->count() }} file(s) · from {{ $files->min('delete_after')->format('d M') }}</span>
                                <a href="{{ route('assets.index', ['client' => $files->first()->client_id]) }}" class="text-brand-600 hover:underline">Open Brand files</a>
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>
        </div>
    </div>
</x-app-layout>
