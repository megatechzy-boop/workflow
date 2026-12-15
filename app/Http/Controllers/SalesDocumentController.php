<?php

namespace App\Http\Controllers;

use App\Models\SalesDocument;
use App\Support\FileStore;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/** Sales > Documents: the Admin uploads; the sales team (and Admin) previews, downloads and sends them on WhatsApp */
class SalesDocumentController extends Controller
{
    /** pdf, photos, videos, Word, Excel, PowerPoint */
    private const TYPES = 'pdf,jpg,jpeg,png,webp,gif,mp4,mov,doc,docx,xls,xlsx,ppt,pptx';

    private const MAX_MB = 100;

    public function index(Request $request): View
    {
        $folders = SalesDocument::selectRaw('folder, COUNT(*) as n')->groupBy('folder')->orderBy('folder')->pluck('n', 'folder');
        $folder = $folders->has($request->folder) ? $request->folder : null;

        return view('crm.documents.index', [
            'documents' => SalesDocument::when($folder, fn ($q, $f) => $q->where('folder', $f))->orderBy('folder')->orderBy('title')->get(),
            'folders' => $folders,
            'folder' => $folder,
            'suggestions' => collect(SalesDocument::FOLDERS)->merge($folders->keys())->unique()->values(),
            'maxMb' => min(self::MAX_MB, (int) config('filesystems.max_upload_mb')),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless($request->user()->isAdmin(), 403);
        $data = $request->validate([
            'folder' => ['required', 'string', 'max:60'],
            'files' => ['required', 'array', 'max:20'],
            'files.*' => ['file', 'mimes:'.self::TYPES, 'max:'.min(self::MAX_MB, (int) config('filesystems.max_upload_mb')) * 1024],
        ], ['files.*.mimes' => 'Only PDF, photos, videos, Word, Excel or PowerPoint files.']);

        foreach ($request->file('files') as $file) {
            $name = mb_substr($file->getClientOriginalName(), 0, 255);
            $path = $file->store('sales-documents', 'local');
            try {
                SalesDocument::create([
                    'folder' => trim($data['folder']),
                    'title' => mb_substr(pathinfo($name, PATHINFO_FILENAME), 0, 150) ?: 'Document', // renamed with Edit
                    'path' => $path,
                    'original_name' => $name,
                    'mime' => $file->getMimeType() ?: 'application/octet-stream',
                    'size' => $file->getSize(),
                    'uploaded_by' => $request->user()->id,
                ]);
            } catch (\Throwable $e) {
                Storage::disk('local')->delete($path);
                throw $e;
            }
        }

        return redirect()->route('crm.documents.index', ['folder' => trim($data['folder'])])
            ->with('status', count($request->file('files')).' document(s) uploaded.');
    }

    public function update(Request $request, SalesDocument $document): RedirectResponse
    {
        abort_unless($request->user()->isAdmin(), 403);
        $document->update($request->validate([
            'folder' => ['required', 'string', 'max:60'],
            'title' => ['required', 'string', 'max:150'],
        ]));

        return back()->with('status', 'Document saved.');
    }

    public function destroy(Request $request, SalesDocument $document): RedirectResponse
    {
        abort_unless($request->user()->isAdmin(), 403);
        FileStore::delete([[$document->disk, $document->path]]);
        $document->delete();

        return back()->with('status', 'Document deleted.');
    }

    /** Preview (opens in the browser) or ?download=1 */
    public function file(Request $request, SalesDocument $document): Response
    {
        return $this->respond($document, $request->boolean('download'));
    }

    /** The client's link from WhatsApp: signed, no login */
    public function public(SalesDocument $document): Response
    {
        return $this->respond($document, $document->kind() === 'file');
    }

    private function respond(SalesDocument $document, bool $download): Response
    {
        if ($download) {
            return FileStore::respond($document->disk, $document->path, $document->fileName());
        }

        return FileStore::respond($document->disk, $document->path, null, $document->mime);
    }
}
