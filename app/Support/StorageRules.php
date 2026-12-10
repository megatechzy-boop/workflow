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
 * Keeps the server disk and R2's free 10 GB in check (decided with the owner):
 * - Customer uploads: not pinned = on R2 and deleted 60 days after upload (the Customer + team told 15 days before);
 *   pinned = on this server, kept. Team uploads (logo, brand kit, library) = on this server, never deleted.
 * - Posts: old versions' files (V1, V2 ...) go 7 days after the post is Published; the final files move to R2 and stay.
 * - R2 over 8.5 GB: Admins are told (nothing is deleted for that).
 */
class StorageRules
{
    public const R2_ALERT_BYTES = 8.5 * 1024 ** 3;

    /** Final files of a post move to R2 this long after it went live (the work around publishing is over by then) */
    public const OFFLOAD_AFTER_PUBLISH_HOURS = 24;

    public const OLD_VERSIONS_DAYS = 7;

    public const PAUSE_KEY = 'storage-offload-paused';

    public const PAUSE_MINUTES = 15;

    /**
     * Move files between this server and R2 (storage:offload, every minute). Stops starting new files after $seconds
     * (0 = no limit, for the first big move). Returns [moved to R2, moved back to this server, failed].
     */
    public static function offload(int $seconds = 45): array
    {
        if (! FileStore::r2Ready() || Cache::has(self::PAUSE_KEY)) {
            return [0, 0, 0];
        }
        $until = $seconds > 0 ? microtime(true) + $seconds : INF;
        $up = $down = $failed = 0;
        // One failed move (R2 down, wrong keys): stop and wait 15 minutes, so the log does not fill up with the same error
        $timeLeft = function () use (&$failed, $until) {
            return $failed === 0 && microtime(true) < $until;
        };

        $fromCustomer = fn ($q) => $q->where('role', Role::Client->value);
        // Pinned files and team uploads on R2 come back to this server
        $back = Asset::where('disk', FileStore::R2)->where(fn ($q) => $q->where('pinned', true)->orWhereDoesntHave('uploader', $fromCustomer));
        foreach ($back->lazyById(50) as $asset) {
            if (! $timeLeft()) {
                break;
            }
            $moved = FileStore::move($asset, 'local');
            $moved ? $down++ : ($moved === false ? $failed++ : null);
        }
        // Customer uploads not pinned: to R2 (a few minutes after upload)
        $toR2 = Asset::where('pinned', false)->where('disk', 'local')->whereHas('uploader', $fromCustomer)->where('created_at', '<', now()->subMinutes(10));
        foreach ($toR2->lazyById(50) as $asset) {
            if (! $timeLeft()) {
                break;
            }
            $moved = FileStore::move($asset, FileStore::R2);
            $moved ? $up++ : ($moved === false ? $failed++ : null);
        }
        // Published posts' final files: to R2 a day after going live
        $final = ContentMedia::query()->select('content_media.*')
            ->join('content_versions as versions', 'versions.id', '=', 'content_media.content_version_id')
            ->join('contents', fn ($j) => $j->on('contents.id', '=', 'versions.content_id')->on('versions.number', '=', 'contents.current_version'))
            ->where('contents.status', ContentStatus::Published->value)
            ->where('contents.published_at', '<', now()->subHours(self::OFFLOAD_AFTER_PUBLISH_HOURS))
            ->where('content_media.disk', 'local');
        foreach ($final->lazyById(50, 'content_media.id', 'id') as $media) {
            if (! $timeLeft()) {
                break;
            }
            $moved = FileStore::move($media, FileStore::R2);
            if ($moved) {
                $up++;
                Storage::disk('local')->delete($media->path.'.jpg'); // the JPEG copy for Instagram is not needed any more
            } elseif ($moved === false) {
                $failed++;
            }
        }

        if ($failed) {
            Cache::put(self::PAUSE_KEY, true, now()->addMinutes(self::PAUSE_MINUTES));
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
            'r2_alert' => self::r2Alert(),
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

    /** R2 over 8.5 GB: Admins get a bell (once a week while it stays over) */
    private static function r2Alert(): bool
    {
        if (! FileStore::r2Ready()) {
            return false;
        }
        try {
            $bytes = FileStore::r2Bytes();
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
        if ($bytes < self::R2_ALERT_BYTES || ! Cache::add('r2-storage-alert', true, now()->addDays(7))) {
            return false;
        }
        Notify::send(User::where('role', Role::Admin)->get(), 'Cloud storage almost full',
            'Cloudflare R2 has '.round($bytes / 1024 ** 3, 1).' GB of the free 10 GB. Above 10 GB it costs about $0.015 per GB a month. Delete files you do not need, or add Backblaze B2.',
            route('assets.index'));

        return true;
    }
}
