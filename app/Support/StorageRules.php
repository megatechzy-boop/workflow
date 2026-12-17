<?php

namespace App\Support;

use App\Enums\ContentStatus;
use App\Enums\Role;
use App\Models\Asset;
use App\Models\Client;
use App\Models\ContentMedia;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

/**
 * Keeps the server disk and the clouds' free 10 GB each in check (decided with the owner):
 * - Customer uploads: not pinned = on Cloudflare R2 and deleted 60 days after upload (the Customer + team told 15 days before).
 * - Team uploads (logo, brand kit, library) and pinned Customer uploads = on Backblaze B2, kept for good
 *   (on this server while B2 has no keys).
 * - Posts: old versions' files (V1, V2 ...) go 7 days after the post is Published; the final files move to R2 and stay.
 *   Files of posts still being worked on stay on this server (Meta publishing and file replacing need them here).
 * - A cloud over 8.5 GB: Admins are told (nothing is deleted for that).
 */
class StorageRules
{
    public const R2_ALERT_BYTES = 8.5 * 1024 ** 3;

    /** Final files of a post move to R2 this long after it went live (the work around publishing is over by then) */
    public const OFFLOAD_AFTER_PUBLISH_HOURS = 24;

    public const OLD_VERSIONS_DAYS = 7;

    /** + "-r2" / "-b2": that cloud's moves wait after a failure */
    public const PAUSE_KEY = 'storage-offload-paused';

    public const PAUSE_MINUTES = 15;

    public static function paused(string $cloud): bool
    {
        return Cache::has(self::PAUSE_KEY.'-'.$cloud);
    }

    public static function unpause(): void
    {
        foreach (FileStore::CLOUDS as $cloud) {
            Cache::forget(self::PAUSE_KEY.'-'.$cloud);
        }
    }

    /** Where a brand file belongs now */
    public static function placeFor(Asset $asset): string
    {
        if (! $asset->pinned && $asset->fromCustomer()) {
            return FileStore::r2Ready() ? FileStore::R2 : 'local';
        }

        return FileStore::b2Ready() ? FileStore::B2 : 'local';
    }

    /**
     * Move files to where they belong (storage:offload, every minute). Stops starting new files after $seconds
     * (0 = no limit, for the first big move). One failed move to a cloud (cloud down, wrong keys) stops that
     * cloud's moves for 15 minutes, so the log does not fill up with the same error.
     * Returns [moved to a cloud, moved back to this server, failed].
     */
    public static function offload(int $seconds = 45): array
    {
        // One run at a time (the every-minute job and one started by hand): two runs on one file break each other
        $lock = Cache::lock('storage-offload-run', $seconds > 0 ? 600 : 6 * 3600);
        if (! $lock->get()) {
            return [0, 0, 0];
        }
        try {
            return self::moveAll($seconds);
        } finally {
            $lock->release();
        }
    }

    private static function moveAll(int $seconds): array
    {
        $until = $seconds > 0 ? microtime(true) + $seconds : INF;
        $up = $down = $failed = 0;
        $broken = []; // clouds that failed in this run
        $usable = function (string $disk) use (&$broken): bool {
            return $disk === 'local' || (FileStore::ready($disk) && ! self::paused($disk) && ! in_array($disk, $broken, true));
        };
        $move = function ($file, string $to) use (&$up, &$down, &$failed, &$broken): ?bool {
            $from = FileStore::name($file->disk);
            $moved = FileStore::move($file, $to);
            if ($moved) {
                $to === 'local' ? $down++ : $up++;
            } elseif ($moved === false) {
                $failed++;
                // the cloud that did not answer: the target, or the source when a file comes back
                $broken[] = $to === 'local' ? $from : $to;
            }

            return $moved;
        };

        // Brand files not where they belong (new uploads wait 10 minutes on this server first)
        $candidates = Asset::with('uploader')
            ->where(fn ($q) => $q->where('disk', '!=', 'local')->orWhere('created_at', '<', now()->subMinutes(10)));
        foreach ($candidates->lazyById(100) as $asset) {
            if (microtime(true) >= $until) {
                break;
            }
            $from = FileStore::name($asset->disk);
            $to = self::placeFor($asset);
            if ($from !== $to && $usable($from) && $usable($to)) {
                $move($asset, $to);
            }
        }

        // Published posts' final files: to R2 a day after going live
        if ($usable(FileStore::R2)) {
            $final = ContentMedia::query()->select('content_media.*')
                ->join('content_versions as versions', 'versions.id', '=', 'content_media.content_version_id')
                ->join('contents', fn ($j) => $j->on('contents.id', '=', 'versions.content_id')->on('versions.number', '=', 'contents.current_version'))
                ->where('contents.status', ContentStatus::Published->value)
                ->where('contents.published_at', '<', now()->subHours(self::OFFLOAD_AFTER_PUBLISH_HOURS))
                ->where('content_media.disk', 'local');
            foreach ($final->lazyById(50, 'content_media.id', 'id') as $media) {
                if (microtime(true) >= $until || ! $usable(FileStore::R2)) {
                    break;
                }
                if ($move($media, FileStore::R2)) {
                    Storage::disk('local')->delete($media->path.'.jpg'); // the JPEG copy for Instagram is not needed any more
                }
            }
        }

        foreach (array_unique($broken) as $cloud) {
            Cache::put(self::PAUSE_KEY.'-'.$cloud, true, now()->addMinutes(self::PAUSE_MINUTES));
        }

        return [$up, $down, $failed];
    }

    /** Daily (storage:cleanup). Returns what it did, for the command's output */
    public static function cleanup(): array
    {
        return [
            'notices' => self::noticeBrandFiles(),
            'brand_files_deleted' => self::deleteExpiredBrandFiles(),
            'old_version_files_deleted' => self::deleteOldVersions(),
            'tmp_deleted' => self::clearTmp(),
            'unfinished_uploads_deleted' => ChunkedUploads::clearOld(),
            'r2_alert' => self::cloudAlert(FileStore::R2),
            'b2_alert' => self::cloudAlert(FileStore::B2),
        ];
    }

    /** 15 days before: one message per brand to its Customer(s) and team */
    private static function noticeBrandFiles(): int
    {
        $due = Asset::where('pinned', false)->whereNull('delete_notice_at')
            ->where('delete_after', '<=', now()->addDays(Asset::NOTICE_DAYS))->get();
        foreach ($due->groupBy('client_id') as $clientId => $files) {
            $client = Client::find($clientId);
            if (! $client) {
                continue;
            }
            $date = $files->min('delete_after')->format('d M');
            $count = $files->count();
            $people = User::where('role', Role::Client)->where('client_id', $clientId)->where('is_active', true)->get()
                ->merge(Notify::brandManagers($clientId));
            Notify::send($people, 'Files will be deleted soon',
                "$count file(s) the Customer uploaded to {$client->name}'s Brand files will be deleted from $date (60 days after upload). Download the ones you need. The team can pin files to keep them.",
                route('assets.index', ['client' => $clientId]));
            ClientWhatsApp::filesExpiring($client, $count, $files->min('delete_after')->format('d M Y'));
            Asset::whereKey($files->modelKeys())->update(['delete_notice_at' => now()]);
        }

        return $due->count();
    }

    /** Not pinned, past the date, and its people were told at least 14 days ago (a missed day of the cron never skips the notice) */
    private static function deleteExpiredBrandFiles(): int
    {
        $count = 0;
        Asset::where('pinned', false)->where('delete_after', '<=', now())
            ->whereNotNull('delete_notice_at')->where('delete_notice_at', '<=', now()->subDays(Asset::NOTICE_DAYS - 1))
            ->lazyById(100)->each(function (Asset $asset) use (&$count) {
                $asset->delete(); // the model removes the file from its disk
                $count++;
            });

        return $count;
    }

    /** V1, V2 ... of a post Published 7+ days ago: files go, comments and history stay */
    private static function deleteOldVersions(): int
    {
        $old = ContentMedia::query()->select('content_media.*')
            ->join('content_versions as versions', 'versions.id', '=', 'content_media.content_version_id')
            ->join('contents', 'contents.id', '=', 'versions.content_id')
            ->whereColumn('versions.number', '<', 'contents.current_version')
            ->where('contents.status', ContentStatus::Published->value)
            ->where('contents.published_at', '<=', now()->subDays(self::OLD_VERSIONS_DAYS))
            ->get();
        if ($old->isNotEmpty()) {
            FileStore::deleteMedia($old);
            ContentMedia::whereKey($old->modelKeys())->delete();
        }

        return $old->count();
    }

    /** Copies of R2 files made for a ZIP or an Instagram upload */
    private static function clearTmp(): int
    {
        $disk = Storage::disk('local');
        $old = array_filter($disk->files('tmp'), fn ($f) => $disk->lastModified($f) < now()->subDay()->getTimestamp());
        $disk->delete($old);

        return count($old);
    }

    /** A cloud over 8.5 GB: Admins get a bell (once a week while it stays over) */
    private static function cloudAlert(string $cloud): bool
    {
        if (! FileStore::ready($cloud)) {
            return false;
        }
        try {
            $bytes = FileStore::bytes($cloud);
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
        if ($bytes < self::R2_ALERT_BYTES || ! Cache::add("$cloud-storage-alert", true, now()->addDays(7))) {
            return false;
        }
        $name = FileStore::NAMES[$cloud];
        Notify::send(User::where('role', Role::Admin)->get(), 'Cloud storage almost full',
            "$name has ".round($bytes / 1024 ** 3, 1).' GB of the free 10 GB. Above 10 GB it costs a little per GB each month (Settings > Storage). Delete files you do not need.',
            route('admin.storage.index'));

        return true;
    }
}
