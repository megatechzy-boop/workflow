<?php

namespace App\Http\Controllers;

use App\Support\ChunkedUploads;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * One 5 MB piece of a file (resources/js/upload-progress.js). A weak network then only sends that piece again,
 * not the whole video; the form itself is sent once every piece is here (App\Http\Middleware\AssembleChunkedUploads).
 */
class UploadChunkController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $max = ChunkedUploads::maxChunks();
        $data = $request->validate([
            'id' => ['required', 'uuid'],
            'index' => ['required', 'integer', 'min:0', 'lt:total'],
            'total' => ['required', 'integer', 'min:1', 'max:'.$max],
            'chunk' => ['required', 'file', 'max:'.(ChunkedUploads::CHUNK_KB + 1024)],
        ]);

        ChunkedUploads::savePart($request->user()->id, strtolower($data['id']), (int) $data['index'], $request->file('chunk'));

        return response()->json(['ok' => true]);
    }
}
