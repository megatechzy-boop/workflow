<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Files sent in 5 MB pieces (resources/js/upload-progress.js): each piece is kept on the local disk under
 * chunks/{user}/{upload id}/, and when the form comes the pieces are joined into one file that the
 * controller gets as a normal upload. Left-over pieces (upload given up) go after a day (storage:cleanup).
 */
class ChunkedUploads
{
    public const CHUNK_KB = 5120; // the browser's piece size (5 MB)

    public const DIR = 'chunks';

    public static function maxChunks(): int
    {
        return (int) ceil(config('filesystems.max_upload_mb') * 1024 / self::CHUNK_KB) + 1;
    }

    public static function dir(int $userId, string $id): string
    {
        return self::DIR.'/'.$userId.'/'.$id;
    }

    public static function savePart(int $userId, string $id, int $index, UploadedFile $chunk): void
    {
        Storage::disk('local')->putFileAs(self::dir($userId, $id), $chunk, $index.'.part'); // a piece sent twice just replaces itself
    }

    /**
     * Join the pieces of one file. Throws a validation error (shown on the form's page) when a piece is missing.
     */
    public static function assemble(int $userId, string $id, int $total, string $name, ?string $type, string $errorKey = 'upload'): UploadedFile
    {
        $disk = Storage::disk('local');
        $dir = self::dir($userId, $id);
        for ($i = 0; $i < $total; $i++) {
            if (! $disk->exists("$dir/$i.part")) {
                throw ValidationException::withMessages([$errorKey => 'The file "'.$name.'" did not arrive completely. Please upload it again.']);
            }
        }

        $path = $disk->path("$dir/file");
        $out = fopen($path, 'wb');
        for ($i = 0; $i < $total; $i++) {
            $in = fopen($disk->path("$dir/$i.part"), 'rb');
            stream_copy_to_stream($in, $out);
            fclose($in);
            $disk->delete("$dir/$i.part"); // no double space on the server
        }
        fclose($out);

        return new UploadedFile($path, $name, $type ?: null, UPLOAD_ERR_OK, true);
    }

    public static function forget(int $userId, string $id): void
    {
        Storage::disk('local')->deleteDirectory(self::dir($userId, $id));
    }

    /** Pieces of uploads not finished within a day. Returns how many uploads were removed. */
    public static function clearOld(): int
    {
        $disk = Storage::disk('local');
        $removed = 0;
        foreach ($disk->directories(self::DIR) as $userDir) {
            foreach ($disk->directories($userDir) as $upload) {
                $files = $disk->files($upload);
                $newest = $files ? max(array_map(fn ($f) => $disk->lastModified($f), $files)) : 0;
                if ($newest < now()->subDay()->getTimestamp()) {
                    $disk->deleteDirectory($upload);
                    $removed++;
                }
            }
        }

        return $removed;
    }
}
