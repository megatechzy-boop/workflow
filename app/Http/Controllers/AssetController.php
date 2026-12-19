<?php

namespace App\Http\Controllers;

use App\Enums\ContentStatus;
use App\Enums\Permission;
use App\Enums\Role;
use App\Models\Asset;
use App\Models\CalendarItem;
use App\Models\Client;
use App\Models\ContentMedia;
use App\Models\Reshoot;
use App\Models\User;
use App\Support\FileStore;
use App\Support\Notify;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/** Brand library: customer/team photos and videos (can be linked to a calendar row) */
class AssetController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        $isCustomer = $user->role === Role::Client;
        $brands = $isCustomer ? Client::whereKey($user->client_id)->get() : Client::orderBy('name')->when($user->brandLimit(), fn ($q, $ids) => $q->whereIn('id', $ids))->get();
        abort_if($brands->isEmpty(), 404, 'No brand found.');

        // Several brands and none picked: one folder per brand instead of a dropdown
        if ($brands->count() > 1 && ! $request->client) {
            $counts = Asset::whereIn('client_id', $brands->modelKeys())->selectRaw('client_id, COUNT(*) as n')->groupBy('client_id')->pluck('n', 'client_id');

            return view('assets.folders', compact('brands', 'counts'));
        }
        $client = $isCustomer ? $brands->first() : ($brands->firstWhere('id', (int) $request->client) ?? $brands->first());

        // Published posts' files (final version), in their own folders: videos (reels) and photos (posts + carousel slides)
        $published = fn (string $kind) => ContentMedia::query()
            ->select('content_media.*', 'items.post_date as post_date', 'contents.post_type as post_type', 'contents.id as post_id')
            ->join('content_versions as versions', 'versions.id', '=', 'content_media.content_version_id')
            ->join('contents', fn ($j) => $j->on('contents.id', '=', 'versions.content_id')->on('versions.number', '=', 'contents.current_version'))
            ->join('tasks', 'tasks.id', '=', 'contents.task_id')
            ->join('calendar_items as items', 'items.id', '=', 'tasks.calendar_item_id')
            ->join('calendars', 'calendars.id', '=', 'items.calendar_id')
            ->where('calendars.client_id', $client->id)
            ->where('contents.status', ContentStatus::Published->value)
            ->where('content_media.kind', $kind);
        $folders = ['files' => Asset::where('client_id', $client->id)->count(), 'videos' => $published('video')->count(), 'photos' => $published('image')->count()];
        $folder = in_array($request->folder, ['videos', 'photos'], true) ? $request->folder : 'files';
        // Brand files split by kind: All / Photos / Videos (raw footage)
        $kinds = ['photos' => Asset::where('client_id', $client->id)->where('mime', 'like', 'image/%')->count(),
            'videos' => Asset::where('client_id', $client->id)->where('mime', 'like', 'video/%')->count()];
        $kind = in_array($request->kind, ['photos', 'videos'], true) ? $request->kind : null;

        // A post's file has no size in the database, so size is only for Brand files
        $sorts = ['newest' => 'Newest first', 'name' => 'Name A to Z'] + ($folder === 'files' ? ['size' => 'Biggest first'] : []);
        $sort = is_string($request->sort) && isset($sorts[$request->sort]) ? $request->sort : 'newest';

        if (in_array($folder, ['videos', 'photos'], true)) {
            $query = $published($folder === 'videos' ? 'video' : 'image');
            $months = (clone $query)->pluck('post_date')->filter()->map(fn ($d) => substr((string) $d, 0, 7))->unique()->sortDesc()->values();
            $month = $months->contains($request->month) ? $request->month : null;
            $media = $query
                ->when($month, fn ($q) => $q->whereBetween('items.post_date', [$month.'-01', \Illuminate\Support\Carbon::parse($month.'-01')->endOfMonth()->toDateString().' 23:59:59']))
                ->when($sort === 'name', fn ($q) => $q->orderBy('content_media.original_name'))
                ->orderByDesc('items.post_date')->orderByDesc('contents.id')->orderBy('content_media.sort_order')
                ->paginate(40)->withQueryString();
            // A reel's cover is its video's picture
            $covers = ContentMedia::whereIn('content_version_id', $media->pluck('content_version_id'))->where('kind', 'cover')->pluck('id', 'content_version_id');

            return view('assets.index', compact('brands', 'client', 'folders', 'folder', 'media', 'months', 'month', 'covers', 'sort', 'sorts'));
        }

        $assets = Asset::with(['uploader', 'item'])
            ->where('client_id', $client->id)
            ->when($request->item, fn ($q, $id) => $q->where('calendar_item_id', $id))
            ->when($kind, fn ($q, $k) => $q->where('mime', 'like', ($k === 'photos' ? 'image' : 'video').'/%'))
            ->when($sort === 'name', fn ($q) => $q->orderBy('original_name'))
            ->when($sort === 'size', fn ($q) => $q->orderByDesc('size'))
            ->latest()->latest('id')
            ->paginate(40)
            ->withQueryString();

        // Team: the brand's posts (last month to 2 months ahead) to put a file under ("Post" picker)
        $user = $request->user();
        $linkRows = $user->role !== Role::Client && ! $user->role->isCreator()
            ? CalendarItem::with('calendar')->whereHas('calendar', fn ($q) => $q->where('client_id', $client->id)->where('status', '!=', \App\Enums\CalendarStatus::Draft))
                ->whereBetween('post_date', [today()->subMonth()->startOfMonth(), today()->addMonths(2)->endOfMonth()])->orderBy('post_date')->get()
            : collect();

        return view('assets.index', compact('brands', 'client', 'assets', 'folders', 'folder', 'kinds', 'kind', 'linkRows', 'sort', 'sorts'));
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'client_id' => ['required', 'exists:clients,id'],
            'calendar_item_id' => ['nullable', 'exists:calendar_items,id'],
            'files' => ['required', 'array', 'max:20'],
            // Photos + videos, up to MAX_UPLOAD_MB (1 GB) per file
            'files.*' => ['file', 'mimetypes:image/jpeg,image/png,image/webp,image/gif,video/mp4,video/quicktime', 'max:'.config('filesystems.max_upload_mb') * 1024],
        ], ['files.*.mimetypes' => 'Only photos (jpg/png/webp/gif) or videos (mp4/mov) are allowed.']);

        $clientId = (int) $data['client_id'];
        abort_unless(Asset::canAccessBrand($user, $clientId), 403);
        if (! empty($data['calendar_item_id'])) {
            // The row must belong to the same brand
            abort_unless(CalendarItem::find($data['calendar_item_id'])->calendar->client_id === $clientId, 422);
        }

        $stored = [];
        try {
            DB::transaction(function () use ($request, $data, $clientId, $user, &$stored) {
                foreach ($request->file('files') as $file) {
                    $stored[] = $path = $file->store("assets/{$clientId}", 'local');
                    Asset::create([
                        'client_id' => $clientId,
                        'calendar_item_id' => $data['calendar_item_id'] ?? null,
                        'uploaded_by' => $user->id,
                        'path' => $path,
                        'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
                        'mime' => $file->getMimeType(),
                        'size' => $file->getSize(),
                    ]);
                }
            });
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($stored); // remove the files if the DB write fails
            throw $e;
        }

        // Several files are sent one per request ("X-Upload-Part: 2/4"): tell the team once, after the last one
        [$part, $parts] = array_map('intval', explode('/', $request->header('X-Upload-Part', '1/1')) + [1 => 1]);
        $total = $parts > 1 ? $parts : count($stored);
        // A new video for an open reshoot tells the team by itself
        $reshot = $part >= $parts && ! empty($data['calendar_item_id']) && Reshoot::received(CalendarItem::find($data['calendar_item_id']));
        if ($user->role === Role::Client && $part >= $parts && ! $reshot) {
            $this->notifyTeam($clientId, $data['calendar_item_id'] ?? null, $total);
        }

        return back()->with('status', $total.' file(s) uploaded.');
    }

    /** Customer uploaded files => tell the row's Designer/Editor + calendar owner (or the planners for the library) */
    private function notifyTeam(int $clientId, ?int $itemId, int $count): void
    {
        $brand = Client::find($clientId)->name;
        $item = $itemId ? CalendarItem::with(['task.assignee', 'calendar.creator'])->find($itemId) : null;

        if ($item) {
            Notify::send(array_filter([$item->task?->assignee, $item->calendar->creator]),
                'Customer sent files', "$brand uploaded $count file(s) for the ".($item->post_date?->format('d M') ?? 'undated').' post.',
                route('calendars.show', $item->calendar));
        } else {
            Notify::send(User::withPermission(Permission::ManageCalendars, $clientId),
                'Customer sent files', "$brand uploaded $count file(s) to the brand library.",
                route('assets.index', ['client' => $clientId]));
        }
    }

    /** Preview (image/video inline) */
    public function show(Request $request, Asset $asset): Response
    {
        abort_unless($asset->canOpen($request->user()), 403);

        return FileStore::respond($asset->disk, $asset->path, null, $asset->mime);
    }

    public function download(Request $request, Asset $asset): Response
    {
        abort_unless($asset->canOpen($request->user()), 403);

        return FileStore::respond($asset->disk, $asset->path, $asset->original_name);
    }

    /**
     * Several ticked files as one ZIP (browsers block several downloads at once, phones keep only one); one file = that file.
     * ids = brand files, or with type=media the files of Published posts. At most ZIP_MB together: cloud files are copied here first.
     */
    public function zip(Request $request): Response
    {
        $data = $request->validate(['type' => ['nullable', 'in:media'], 'ids' => ['required', 'array', 'max:100'], 'ids.*' => ['integer']]);
        if (($data['type'] ?? null) === 'media') {
            $files = ContentMedia::with('version.content.task.item.calendar.client')->findMany($data['ids']);
            $files->each(fn ($m) => Gate::authorize('view', $m->version->content));
            $names = $files->map(fn ($m) => ContentController::fileName($m->version->content, $m));
            $brand = $files->first()?->version->content->task->item->calendar->client;
        } else {
            $files = Asset::with('client')->findMany($data['ids']);
            $files->each(fn ($a) => abort_unless($a->canOpen($request->user()), 403));
            $names = $files->map(fn ($a) => $a->original_name);
            $brand = $files->first()?->client;
        }
        if ($files->isEmpty()) {
            return back()->withErrors(['bulk' => 'These files are not here any more.']);
        }
        if ($files->count() === 1) {
            return FileStore::respond($files[0]->disk, $files[0]->path, $names[0]);
        }
        // A post's file has no size in the database: ask the disk (a file that is gone counts 0 and is named below)
        $bytes = $files->sum(fn ($f) => $f->size ?? rescue(fn () => FileStore::disk($f->disk)->size($f->path), 0, false));
        if ($bytes > Asset::ZIP_MB * 1048576) {
            return back()->withErrors(['bulk' => 'Together these files are more than '.Asset::ZIP_MB.' MB. Tick fewer files, or download the big videos one by one.']);
        }

        $zipPath = tempnam(sys_get_temp_dir(), 'zip');
        $zip = new \ZipArchive;
        $zip->open($zipPath, \ZipArchive::OVERWRITE);
        $used = [];
        foreach ($files->values() as $i => $file) {
            try {
                $path = FileStore::localPath($file->disk, $file->path);
            } catch (\Throwable $e) {
                report($e);
                $path = null;
            }
            if (! $path || ! is_file($path)) {
                @unlink($zipPath);

                return back()->withErrors(['bulk' => '"'.$names[$i].'" could not be opened, so nothing was downloaded. Untick it and try again.']);
            }
            // Two files with the same name: "photo.jpg", "photo (2).jpg"
            $name = str_replace(['/', '\\'], ' ', $names[$i]);
            $n = $used[mb_strtolower($name)] = ($used[mb_strtolower($name)] ?? 0) + 1;
            if ($n > 1) {
                $ext = pathinfo($name, PATHINFO_EXTENSION);
                $name = pathinfo($name, PATHINFO_FILENAME)." ($n)".($ext !== '' ? '.'.$ext : '');
            }
            $zip->addFile($path, $name);
            $zip->setCompressionName($name, \ZipArchive::CM_STORE); // photos / videos are compressed already
        }
        $zip->close();

        return response()->download($zipPath, (Str::slug($brand->name) ?: 'files').'-'.$files->count().'-files.zip')->deleteFileAfterSend();
    }

    /** Ticked brand files together: delete, pin or put under a post. A file this person may not change is left out and counted. */
    public function bulk(Request $request): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'action' => ['required', 'in:delete,pin,link'],
            'ids' => ['required', 'array', 'max:100'], 'ids.*' => ['integer'],
            'calendar_item_id' => ['required_if:action,link', 'nullable', 'integer', 'exists:calendar_items,id'],
        ], ['ids.required' => 'Tick at least one file.', 'calendar_item_id.required_if' => 'Pick a post first.']);
        $all = Asset::with('uploader')->findMany($data['ids']);
        $files = $all->filter(fn (Asset $a) => match ($data['action']) {
            'delete' => $a->canDelete($user),
            'pin' => ! $a->pinned && $a->canPin($user),
            'link' => $a->canLink($user),
        })->values();
        abort_if($files->isEmpty() && $data['action'] !== 'pin', 403);

        if ($data['action'] === 'delete') {
            $files->each->delete(); // one by one: each also removes its stored file
            $done = 'deleted';
        } elseif ($data['action'] === 'pin') {
            $files->each(fn (Asset $a) => $this->setPin($a, true));
            $done = 'pinned: kept for good';
        } else {
            $item = CalendarItem::with(['calendar.client', 'task.assignee'])->find($data['calendar_item_id']);
            abort_if($files->contains(fn ($a) => $a->client_id !== $item->calendar->client_id), 422);
            Asset::whereKey($files->modelKeys())->update(['calendar_item_id' => $item->id]);
            $this->notifyLinked($user, $item, $files->count() === 1 ? '"'.$files[0]->original_name.'"' : $files->count().' files');
            $done = 'added to the '.($item->post_date?->format('d M') ?? 'undated').' post';
        }
        $left = $all->count() - $files->count();

        return back()->with('status', $files->count().' '.Str::plural('file', $files->count()).' '.$done.'.'.($left ? " $left left as ".($left === 1 ? 'it was.' : 'they were.') : ''));
    }

    private function setPin(Asset $asset, bool $pin): void
    {
        $asset->forceFill([
            'pinned' => $pin,
            'delete_after' => $pin ? null : now()->addDays(Asset::KEEP_DAYS),
            'delete_notice_at' => null,
        ])->save();
    }

    /** The row's Designer / Editor hears about files put under their post */
    private function notifyLinked(User $by, CalendarItem $item, string $what): void
    {
        if (! Reshoot::received($item) && $item->task?->assignee) {
            Notify::send([$item->task->assignee], 'File added for a post',
                $by->name.' added '.$what.' to the '.$item->post_date?->format('d M').' post of '.$item->calendar->client->name.'.',
                route('tasks.show', $item->task));
        }
    }

    /** Pin = keep for good (logo, brand kit): stays on this server, never deleted. Unpin = the 60 days start again */
    public function pin(Request $request, Asset $asset): RedirectResponse
    {
        abort_unless($asset->canPin($request->user()), 403);
        $pin = ! $asset->pinned;
        $this->setPin($asset, $pin);

        return back()->with('status', $pin ? 'Pinned: this file is kept for good.' : 'Unpinned: this file will be deleted on '.$asset->delete_after->format('d M Y').'.');
    }

    /** New file name (the extension stays) */
    public function rename(Request $request, Asset $asset): RedirectResponse
    {
        abort_unless($asset->canRename($request->user()), 403);
        $name = trim($request->validate(['name' => ['required', 'string', 'max:200']])['name']);
        $name = trim(preg_replace('~[\\\\/:*?"<>|\x00-\x1F]+~', ' ', $name)); // no characters a file name cannot hold
        if ($name === '') {
            return back()->withErrors(['name' => 'Type a name.']);
        }
        if ($asset->extension() !== '' && str_ends_with(mb_strtolower($name), mb_strtolower($asset->extension()))) {
            $name = mb_substr($name, 0, -mb_strlen($asset->extension())); // typed with the extension: not twice
        }
        $asset->update(['original_name' => mb_substr($name, 0, 240).$asset->extension()]);

        return back()->with('status', 'File renamed.');
    }

    /** Team puts a file under a post (or takes it off): it then shows in that calendar row and on its task */
    public function link(Request $request, Asset $asset): RedirectResponse
    {
        abort_unless($asset->canLink($request->user()), 403);
        $itemId = $request->validate(['calendar_item_id' => ['nullable', 'integer', 'exists:calendar_items,id']])['calendar_item_id'] ?? null;
        $item = $itemId ? CalendarItem::with(['calendar', 'task.assignee'])->find($itemId) : null;
        abort_if($item && $item->calendar->client_id !== $asset->client_id, 422);

        $asset->update(['calendar_item_id' => $item?->id]);
        if ($item) {
            $this->notifyLinked($request->user(), $item, '"'.$asset->original_name.'"');
        }

        return back()->with('status', $item ? 'File added to the '.($item->post_date?->format('d M') ?? 'undated').' post.' : 'File taken off the post.');
    }

    /** The uploader or an Admin can delete */
    public function destroy(Request $request, Asset $asset): RedirectResponse
    {
        abort_unless($asset->canDelete($request->user()), 403);

        $asset->delete();

        return back()->with('status', 'File deleted.');
    }
}
