<?php

namespace App\Http\Middleware;

use App\Support\ChunkedUploads;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A form whose files were sent before in pieces (upload-progress.js) carries _chunked[n][field|id|total|name|type]
 * instead of the files. The pieces are joined here and put back under the form's own field names, so every
 * controller and its validation see a normal upload. The joined files are removed after the answer.
 */
class AssembleChunkedUploads
{
    public function handle(Request $request, Closure $next): Response
    {
        $list = $request->input('_chunked');
        $user = $request->user();
        if (! is_array($list) || ! $user) {
            return $next($request);
        }
        $request->request->remove('_chunked');

        $ids = [];
        try {
            $files = $request->files->all();
            foreach ($list as $item) {
                $id = strtolower((string) ($item['id'] ?? ''));
                $total = (int) ($item['total'] ?? 0);
                $field = (string) ($item['field'] ?? '');
                if (! preg_match('/^[0-9a-f-]{36}$/', $id) || $total < 1 || $total > ChunkedUploads::maxChunks() || $field === '') {
                    continue;
                }
                $ids[] = $id;
                $file = ChunkedUploads::assemble($user->id, $id, $total, mb_substr((string) ($item['name'] ?? 'file'), 0, 200), $item['type'] ?? null,
                    strtok($field, '[')); // the error shows under the form's own field
                $this->put($files, $field, $file);
            }
            $request->files->replace($files);

            return $next($request);
        } finally {
            foreach ($ids as $id) {
                ChunkedUploads::forget($user->id, $id);
            }
        }
    }

    /** "video" sets the field, "files[]" adds to it, "rows[3][files][]" goes inside */
    private function put(array &$files, string $field, $file): void
    {
        preg_match_all('/[^\[\]]+|\[\]/', $field, $m);
        $keys = $m[0];
        $append = end($keys) === '[]';
        $keys = array_values(array_filter($keys, fn ($k) => $k !== '[]'));
        $ref = &$files;
        foreach ($keys as $i => $key) {
            $last = $i === count($keys) - 1;
            if ($last && ! $append) {
                $ref[$key] = $file;

                return;
            }
            if (! isset($ref[$key]) || ! is_array($ref[$key])) {
                $ref[$key] = [];
            }
            $ref = &$ref[$key];
        }
        $ref[] = $file;
    }
}
