<?php

namespace App\Support;

use App\Models\Asset;
use App\Models\ContentMedia;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * Big files (brand files, posts' files) live on this server ('local') or on Cloudflare R2 ('r2').
 * New uploads are saved here as before; `storage:offload` moves brand files (not pinned ones)
 * and published posts' final files to R2. Everything that opens such a file goes through here.
 */
class FileStore
{
    public const R2 = 'r2';

    /** R2 keys are in the .env */
    public static function r2Ready(): bool
    {
        $r2 = config('filesystems.disks.r2');

        return filled($r2['bucket'] ?? null) && filled($r2['key'] ?? null) && filled($r2['secret'] ?? null) && filled($r2['endpoint'] ?? null);
    }

    public static function disk(?string $name): Filesystem
    {
        return Storage::disk($name === self::R2 ? self::R2 : 'local');
    }

    /** Show (inline) or download a file. R2: a 3-hour signed link to R2 itself, so video seeking works and the server sends nothing */
    public static function respond(string $disk, string $path, ?string $downloadName = null, ?string $mime = null): Response
    {
        if ($disk !== self::R2) {
            $file = Storage::disk('local')->path($path);

            return $downloadName ? response()->download($file, $downloadName) : response()->file($file);
        }

        $options = ['ResponseCacheControl' => 'private, max-age=10800'];
        if ($downloadName) {
            $fallback = preg_replace('/[^\x20-\x7E]|[%\/\\\\"]/', '_', $downloadName);
            $options['ResponseContentDisposition'] = HeaderUtils::makeDisposition('attachment', $downloadName, $fallback);
        }
        if ($mime) {
            $options['ResponseContentType'] = $mime;
        }

        return redirect()->away(Storage::disk(self::R2)->temporaryUrl($path, now()->addHours(3), $options))
            ->setPrivate()->setMaxAge(0); // the link expires: never keep the redirect
    }

    /** A path on this server for code that needs a real file (ZIP, Instagram upload). R2 files are copied into tmp/ (cleared after a day) */
    public static function localPath(string $disk, string $path): string
    {
        if ($disk !== self::R2) {
            return Storage::disk('local')->path($path);
        }
        $copy = 'tmp/'.sha1($path).'.'.pathinfo($path, PATHINFO_EXTENSION);
        $local = Storage::disk('local');
        if (! $local->exists($copy)) {
            $local->writeStream($copy, Storage::disk(self::R2)->readStream($path));
        }

        return $local->path($copy);
    }

    /** Copy a file (from wherever it is) to a path on this server */
    public static function copyToLocal(string $disk, string $from, string $to): void
    {
        if ($disk === self::R2) {
            Storage::disk('local')->writeStream($to, Storage::disk(self::R2)->readStream($from));
        } else {
            Storage::disk('local')->copy($from, $to);
        }
    }

    /** Delete files, each from its own disk. $files: [[disk, path], ...]. R2 errors are reported, never stop the caller */
    public static function delete(iterable $files): void
    {
        foreach (collect($files)->groupBy(0) as $disk => $group) {
            $paths = $group->pluck(1)->filter()->all();
            try {
                self::disk((string) $disk)->delete($paths);
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    /** A post file + the JPEG copy made for Instagram (that one always stays on this server) */
    public static function deleteMedia(iterable $media): void
    {
        $media = collect($media);
        self::delete($media->map(fn (ContentMedia $m) => [$m->disk, $m->path]));
        Storage::disk('local')->delete($media->flatMap(fn (ContentMedia $m) => array_filter([$m->path.'.jpg', $m->thumb_path]))->all());
    }

    /**
     * Move one file between this server and R2 (same path). The row is changed only after the copy is checked
     * (same size); the old copy is removed last. Returns false (and reports) when it did not work,
     * null when the file is not where the row says (nothing to move: skipped).
     */
    public static function move(Asset|ContentMedia $file, string $to): ?bool
    {
        $from = $file->disk === self::R2 ? self::R2 : 'local';
        if ($from === $to) {
            return true;
        }
        $source = Storage::disk($from);
        $target = Storage::disk($to);
        try {
            if (! $source->exists($file->path)) {
                return null;
            }
            $stream = $source->readStream($file->path);
            $target->writeStream($file->path, $stream);
            if (is_resource($stream)) {
                fclose($stream);
            }
            if ($target->size($file->path) !== $source->size($file->path)) {
                $target->delete($file->path);

                return false;
            }
            $file->forceFill(['disk' => $to])->save();
            $source->delete($file->path);

            return true;
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    /** Bytes stored on R2 (one list call per 1,000 files) */
    public static function r2Bytes(): int
    {
        return array_sum(array_column(self::usage(self::R2), 'bytes'));
    }

    /** Files and bytes per top folder (assets, contents ...) on a disk: ['assets' => ['files' => 6, 'bytes' => 123], ...] */
    public static function usage(string $disk): array
    {
        $out = [];
        $add = function (string $path, int $bytes) use (&$out) {
            $top = str_contains($path, '/') ? strstr($path, '/', true) : '';
            $out[$top] ??= ['files' => 0, 'bytes' => 0];
            $out[$top]['files']++;
            $out[$top]['bytes'] += $bytes;
        };
        if ($disk === self::R2) {
            foreach (Storage::disk(self::R2)->listContents('', true) as $item) {
                if ($item->isFile()) {
                    $add($item->path(), (int) $item->fileSize());
                }
            }
        } else {
            $local = Storage::disk('local');
            foreach (['assets', 'contents'] as $folder) { // the big ones; chat, thumbs, GBP images are small
                foreach ($local->allFiles($folder) as $path) {
                    $add($path, (int) $local->size($path));
                }
            }
        }

        return $out;
    }
}
