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
        $clouds = collect(FileStore::CLOUDS)->mapWithKeys(fn ($c) => [$c => FileStore::ready($c)]);
        $error = null;
        // Sizes need a list of every file on the clouds and on the server: counted at most every 10 minutes (Refresh counts now)
        $usage = Cache::get('storage-usage');
        if (! $usage) {
            $usage = ['local' => FileStore::usage('local'), 'at' => now()];
            foreach ($clouds as $cloud => $ready) {
                try {
                    $usage[$cloud] = $ready ? FileStore::usage($cloud) : [];
                } catch (\Throwable $e) {
                    report($e);
                    $usage[$cloud] = [];
                    $error = 'Could not read '.FileStore::NAMES[$cloud].' just now. Try Refresh in a minute; the Problem log has the reason.';
                }
            }
            if (! $error) {
                Cache::put('storage-usage', $usage, now()->addMinutes(10));
            }
        }

        $customer = fn ($q) => $q->where('role', Role::Client->value);
        $finalMedia = fn () => ContentMedia::query()
            ->join('content_versions as versions', 'versions.id', '=', 'content_media.content_version_id')
            ->join('contents', 'contents.id', '=', 'versions.content_id');
        $perPlace = fn ($query) => (clone $query)->selectRaw('disk, COUNT(*) as n')->groupBy('disk')->pluck('n', 'disk');

        $rows = [
            ['Customer uploads', 'R2, deleted '.Asset::KEEP_DAYS.' days after upload; pinned ones go to B2 and are kept', $perPlace(Asset::whereHas('uploader', $customer))],
            ['Team uploads', 'Logo, brand kit, library: B2, kept for good', $perPlace(Asset::whereDoesntHave('uploader', $customer))],
            ['Post files', 'Final files: R2 a day after Published. V1, V2… go 7 days after Published. Posts being worked on stay on the server', $perPlace(ContentMedia::query())],
        ];

        // Files not yet where they belong
        $waiting = Asset::with('uploader')->get()->filter(fn (Asset $a) => FileStore::name($a->disk) !== StorageRules::placeFor($a))->count()
            + ($clouds[FileStore::R2] ? $finalMedia()->whereColumn('versions.number', 'contents.current_version')
                ->where('contents.status', ContentStatus::Published->value)->where('content_media.disk', 'local')->count() : 0);

        $soon = Asset::where('pinned', false)->whereNotNull('delete_after')->where('delete_after', '<=', now()->addDays(Asset::NOTICE_DAYS))
            ->with('client:id,name')->orderBy('delete_after')->get();

        return view('admin.storage', [
            'clouds' => $clouds,
            'error' => $error,
            'usage' => $usage,
            'bytes' => collect(['local' => 0] + $clouds->all())->map(fn ($x, $place) => array_sum(array_column($usage[$place] ?? [], 'bytes'))),
            'freeBytes' => self::FREE_BYTES,
            'alertBytes' => StorageRules::R2_ALERT_BYTES,
            'disk' => ['free' => @disk_free_space(storage_path()) ?: null, 'total' => @disk_total_space(storage_path()) ?: null],
            'rows' => $rows,
            'paused' => $clouds->keys()->filter(fn ($c) => StorageRules::paused($c))->values(),
            'waiting' => $waiting,
            'oldVersions' => $finalMedia()->whereColumn('versions.number', '<', 'contents.current_version')
                ->where('contents.status', ContentStatus::Published->value)->count(),
            'soon' => $soon->groupBy('client_id'),
            'soonCount' => $soon->count(),
        ]);
    }
}
