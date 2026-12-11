<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ContentStatus;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\ContentMedia;
use App\Support\FileStore;
use App\Support\StorageRules;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;

/** Settings > Storage (Admin): how full R2 and the server are, what moves or goes next */
class StorageController extends Controller
{
    public const FREE_BYTES = 10 * 1024 ** 3;

    public function index(Request $request): View
    {
        if ($request->boolean('refresh')) {
            Cache::forget('storage-usage');
        }
        $r2Ready = FileStore::r2Ready();
        $error = null;
        // Sizes need a list of every file on R2 and on the server: counted at most every 10 minutes (Refresh counts now)
        $usage = Cache::get('storage-usage');
        if (! $usage) {
            try {
                $usage = ['r2' => $r2Ready ? FileStore::usage(FileStore::R2) : [], 'local' => FileStore::usage('local'), 'at' => now()];
                Cache::put('storage-usage', $usage, now()->addMinutes(10));
            } catch (\Throwable $e) {
                report($e);
                $error = 'Could not read R2 just now. Try Refresh in a minute; the Problem log has the reason.';
                $usage = ['r2' => [], 'local' => FileStore::usage('local'), 'at' => now()];
            }
        }

        $customer = fn ($q) => $q->where('role', Role::Client->value);
        $finalMedia = fn () => ContentMedia::query()
            ->join('content_versions as versions', 'versions.id', '=', 'content_media.content_version_id')
            ->join('contents', 'contents.id', '=', 'versions.content_id');
        $count = fn ($query, string $disk) => (clone $query)->where('disk', $disk)->count();

        $customerFiles = Asset::whereHas('uploader', $customer);
        $teamFiles = Asset::whereDoesntHave('uploader', $customer);
        $rows = [
            ['Customer uploads', 'R2, deleted '.Asset::KEEP_DAYS.' days after upload unless pinned', $customerFiles->clone()->where('disk', 'local')->count(), $customerFiles->clone()->where('disk', FileStore::R2)->count()],
            ['Team uploads', 'Logo, brand kit, library: server, kept', $count($teamFiles, 'local'), $count($teamFiles, FileStore::R2)],
            ['Post files', 'Final files: R2 a day after Published. V1, V2… go 7 days after Published', ContentMedia::where('disk', 'local')->count(), ContentMedia::where('disk', FileStore::R2)->count()],
        ];

        $soon = Asset::where('pinned', false)->whereNotNull('delete_after')->where('delete_after', '<=', now()->addDays(Asset::NOTICE_DAYS))
            ->with('client:id,name')->orderBy('delete_after')->get();

        return view('admin.storage', [
            'r2Ready' => $r2Ready,
            'error' => $error,
            'usage' => $usage,
            'r2Bytes' => array_sum(array_column($usage['r2'], 'bytes')),
            'localBytes' => array_sum(array_column($usage['local'], 'bytes')),
            'freeBytes' => self::FREE_BYTES,
            'alertBytes' => StorageRules::R2_ALERT_BYTES,
            'disk' => ['free' => @disk_free_space(storage_path()) ?: null, 'total' => @disk_total_space(storage_path()) ?: null],
            'rows' => $rows,
            'paused' => Cache::has(StorageRules::PAUSE_KEY),
            'waiting' => $customerFiles->clone()->where('pinned', false)->where('disk', 'local')->count()
                + $finalMedia()->whereColumn('versions.number', 'contents.current_version')
                    ->where('contents.status', ContentStatus::Published->value)->where('content_media.disk', 'local')->count(),
            'oldVersions' => $finalMedia()->whereColumn('versions.number', '<', 'contents.current_version')
                ->where('contents.status', ContentStatus::Published->value)->count(),
            'soon' => $soon->groupBy('client_id'),
            'soonCount' => $soon->count(),
        ]);
    }
}
