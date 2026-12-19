<?php

namespace App\Http\Controllers;

use App\Enums\ContentStatus;
use App\Enums\CalendarStatus;
use App\Enums\Permission;
use App\Enums\PostType;
use App\Enums\Role;
use App\Models\Calendar;
use App\Models\Client;
use App\Models\Content;
use App\Models\ContentComment;
use App\Models\ContentMedia;
use App\Models\ContentVersion;
use App\Models\MetaPost;
use App\Models\PointEntry;
use App\Models\Reshoot;
use App\Models\Task;
use App\Models\User;
use App\Support\CaptionAi;
use App\Support\FileStore;
use App\Support\Notify;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

class ContentController extends Controller
{
    /** Approvals list: approvers see theirs (+ brand SMMs their brands'), view-all users see everything, Customers their brand */
    public function index(Request $request): View
    {
        $user = $request->user();
        $isCustomer = $user->role === Role::Client;
        abort_unless($isCustomer || $user->hasPermission(Permission::ApproveContent) || $user->hasPermission(Permission::ViewAllTasks), 403);

        $contents = Content::query()
            ->with(['task.item.calendar.client', 'task.assignee', 'approver'])
            ->when($isCustomer, fn ($q) => $q
                ->whereHas('task.item.calendar', fn ($c) => $c->where('client_id', $user->client_id))
                ->whereIn('status', array_filter(ContentStatus::cases(), fn ($s) => $s->visibleToCustomer())))
            ->when(! $isCustomer && ! $user->hasPermission(Permission::ViewAllTasks), fn ($q) => $q->reviewableBy($user))
            ->when($user->brandLimit(), fn ($q, $ids) => $q->whereHas('task.item.calendar', fn ($c) => $c->whereIn('client_id', $ids)))
            ->when($request->client, fn ($q, $id) => $q->whereHas('task.item.calendar', fn ($c) => $c->where('client_id', $id)))
            ->when(PostType::tryFrom($request->string('format')->value()), fn ($q, $type) => $q->where('post_type', 'like', '%'.$type->value)) // also old "linkedin_post"
            ->when($request->status ?? 'pending', fn ($q, $s) => match ($s) {
                'all' => $q,
                'pending' => $q->whereIn('status', $isCustomer ? [ContentStatus::ClientReview] : [ContentStatus::Submitted, ContentStatus::Resubmitted]),
                default => $q->where('status', $s),
            })
            ->latest('updated_at')
            ->paginate(30)
            ->withQueryString();

        return view('contents.index', [
            'contents' => $contents,
            'statuses' => ContentStatus::cases(),
            'clients' => $isCustomer ? collect() : Client::orderBy('name')->when($user->brandLimit(), fn ($q, $ids) => $q->whereIn('id', $ids))->get(['id', 'name']),
        ]);
    }

    /** First upload (V1) of one format on a task */
    public function store(Request $request, Task $task): RedirectResponse
    {
        Gate::authorize('upload', [Content::class, $task]);

        // One upload per format (post / carousel / reel) covers every platform of the row.
        // Uploader may only send formats of their role; the task is done when the assignee's formats are in.
        $allowed = $task->item->formatsFor($request->user()->role);
        $formats = $task->item->formatsFor($task->assignee->role);
        $postType = $request->validate([
            'post_type' => ['required', Rule::in(array_map(fn ($f) => $f->value, $allowed))],
        ], ['post_type.in' => 'This format is not part of your role.'])['post_type'];
        if ($task->contents->contains(fn ($c) => $c->type()->value === $postType)) {
            throw ValidationException::withMessages(['post_type' => 'Content for this format is already uploaded.']);
        }

        $data = $request->validate([
            // Not shown to Designers/Editors; picked automatically below
            'approver_id' => ['nullable', Rule::in(User::withPermission(Permission::ApproveContent)->pluck('id'))],
            ...$this->versionRules(Content::typeOf($postType)),
        ]);
        $approverId = $data['approver_id'] ?? $this->defaultApprover($task);
        if (! $approverId) {
            throw ValidationException::withMessages(['approver_id' => 'No Social Media Manager is available to review this. Please ask an Admin.']);
        }

        $content = DB::transaction(function () use ($request, $task, $postType, $data, $formats, $approverId) {
            $content = $task->contents()->create([
                'post_type' => $postType,
                'approver_id' => $approverId,
                'status' => ContentStatus::Submitted,
            ]);
            $this->storeVersion($request, $content, 1, $data);

            // The task becomes "submitted" once every format of the item is uploaded
            $uploaded = $task->contents()->get()->map(fn ($c) => $c->type())->unique();
            if (collect($formats)->every(fn ($f) => $uploaded->contains($f))) {
                $task->update(['status' => 'submitted', 'submitted_at' => $task->submitted_at ?? now()]);
                Reshoot::cancel($task); // made with the old video after all
                PointEntry::forSubmittedTask($task);
            }

            return $content;
        });

        Notify::send([$content->approver], 'Content needs approval', $this->title($content).' is waiting for your review.', route('contents.show', $content));

        return redirect()->route('contents.show', $content)->with('status', 'Content uploaded and sent to the Approver.');
    }

    /** Quick post (Admin gives the permission): the SMM uploads a ready post, no calendar flow, no Customer approval */
    public function quickCreate(Request $request): View
    {
        abort_unless($request->user()->hasPermission(Permission::QuickPost), 403);

        return view('contents.quick', ['clients' => $this->quickClients($request->user())]);
    }

    public function quickStore(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->hasPermission(Permission::QuickPost), 403);
        $meta = $request->validate([
            'client_id' => ['required', Rule::in($this->quickClients($user)->pluck('id'))],
            'post_type' => ['required', Rule::in([PostType::Post->value, PostType::Carousel->value, PostType::Reel->value])],
            'platforms' => ['required', 'array', 'min:1'],
            'platforms.*' => [Rule::in(['instagram', 'facebook'])],
            'post_date' => ['required', 'date', 'after_or_equal:today'],
            'title' => ['nullable', 'string', 'max:255'],
            'caption' => ['required', 'string', 'max:2200'],
            'hashtags' => ['nullable', 'string', 'max:1000'],
        ], ['caption.required' => 'Write the caption: a post without one cannot be published.']);
        $type = PostType::from($meta['post_type']);
        $files = $request->validate($this->versionRules($type));

        $content = DB::transaction(function () use ($request, $user, $meta, $type, $files) {
            $date = Carbon::parse($meta['post_date']);
            // the post joins its month's calendar (made for it when there is none) so packages, reports and the schedule count it
            $month = $date->copy()->startOfMonth()->startOfDay();
            $calendar = Calendar::where('client_id', $meta['client_id'])->whereDate('month', $month)->first()
                ?? Calendar::create(['client_id' => $meta['client_id'], 'month' => $month, 'status' => CalendarStatus::ClientApproved, 'created_by' => $user->id]);
            $item = $calendar->items()->create([
                'post_date' => $date->toDateString(), 'is_quick' => true, 'client_status' => 'approved',
                'post_types' => array_map(fn ($p) => $p.'_'.$type->value, array_values(array_unique($meta['platforms']))),
                'creative_copy' => $meta['title'] ?: 'Quick post',
            ]);
            $task = $item->task()->create(['assigned_to' => $user->id, 'assigned_by' => $user->id, 'deadline' => $date->toDateString(),
                'status' => 'submitted', 'submitted_at' => now()]);
            $content = $task->contents()->create(['post_type' => $type->value, 'approver_id' => $user->id, 'status' => ContentStatus::Approved, 'current_version' => 1]);
            $this->storeVersion($request, $content, 1, $files + ['caption' => $meta['caption'], 'hashtags' => $meta['hashtags'] ?? null]);
            $this->log($request, $content, 'quick_post', null);

            return $content;
        });

        return redirect()->route('contents.show', $content)->with('status', 'Quick post ready. Publish it now or pick a time below.');
    }

    private function quickClients(User $user)
    {
        return Client::where('is_active', true)->when($user->brandLimit(), fn ($q, $ids) => $q->whereIn('id', $ids))->orderBy('name')->get(['id', 'name']);
    }

    public function show(Request $request, Content $content): View
    {
        Gate::authorize('view', $content);

        $content->load(['task.item.calendar.client', 'task.assignee', 'approver', 'versions.media', 'versions.submitter', 'comments.user', 'comments.version', 'comments.fixer']);
        $version = $content->versions->firstWhere('number', (int) $request->query('v', $content->current_version))
            ?? $content->versions->last();

        return view('contents.show', [
            'content' => $content,
            'version' => $version,
            // @mention hints (Customers do not get the team list)
            'handles' => $request->user()->role === Role::Client ? collect()
                : User::whereNotIn('role', [Role::Client, Role::SalesExecutive])->where('is_active', true)->orderBy('name')->get()->map->handle(),
        ]);
    }

    /** New version after a revision (V2, V3...) */
    public function resubmit(Request $request, Content $content): RedirectResponse
    {
        Gate::authorize('resubmit', $content);

        $data = $request->validate($this->versionRules($content->type()));

        DB::transaction(function () use ($request, $content, $data) {
            $number = $content->current_version + 1;
            // Keep the SMM's caption/hashtags on the new version
            $previous = $content->versions()->where('number', $content->current_version)->first();
            $this->storeVersion($request, $content, $number, ['caption' => $previous?->caption, 'hashtags' => $previous?->hashtags] + $data);
            $content->update(['current_version' => $number, 'status' => ContentStatus::Resubmitted]);
        });

        Notify::send([$content->approver], 'V'.$content->current_version.' resubmitted', $this->title($content).': new version is waiting for your review.', route('contents.show', $content));

        return redirect()->route('contents.show', $content)->with('status', 'New version submitted.');
    }

    public function review(Request $request, Content $content): RedirectResponse
    {
        // Already reviewed (double tap, an old tab, or a refresh) by its SMM / Admin: a popup instead of a 403 page
        $user = $request->user();
        if (! $content->status->awaitingReview() && $content->reviewableBy($user)) {
            return redirect()->route('contents.show', $content)->with('popup', 'This post was already reviewed ('.$content->status->label().'). Nothing more to do here.');
        }
        Gate::authorize('review', $content);

        $data = $request->validate([
            'action' => ['required', Rule::in(['approved', 'revision', 'rejected'])],
            'body' => ['required_if:action,revision', 'nullable', 'string', 'max:5000'],
        ], ['body.required_if' => 'A comment is required for a revision.']);

        $this->smmReview($request, $content, $data['action'], $data['body'] ?? null);

        return back()->with('status', 'Review saved.');
    }

    /** Approvals list: tick posts and approve them together (SMM step or Customer step, whichever the user may do) */
    public function bulkApprove(Request $request): RedirectResponse
    {
        $data = $request->validate(['ids' => ['required', 'array', 'max:100'], 'ids.*' => ['integer']]);

        $done = 0;
        $readyForCustomer = [];
        foreach (Content::with('task.item.calendar.client')->whereKey($data['ids'])->get() as $content) {
            if (Gate::allows('review', $content)) {
                $toCustomer = ! $content->task->item->calendar->client->is_internal && ! $content->minor_fix;
                $this->smmReview($request, $content, 'approved', null, false);
                if ($toCustomer) {
                    $readyForCustomer[$content->task->item->calendar->client_id][] = $content;
                }
            } elseif (Gate::allows('customerReview', $content)) {
                $this->customerDecision($request, $content, 'approved', null);
            } else {
                continue; // already reviewed or not theirs: skipped
            }
            $done++;
        }

        // One push per brand instead of one per post
        foreach ($readyForCustomer as $contents) {
            Notify::send($this->customers($contents[0]), 'Content ready for your approval',
                count($contents).' post(s) are ready for your approval.', route('contents.index'));
        }

        return back()->with('status', "$done post(s) approved.".($done < count($data['ids']) ? ' '.(count($data['ids']) - $done).' skipped (already reviewed).' : ''));
    }

    private function smmReview(Request $request, Content $content, string $action, ?string $body, bool $notifyCustomers = true): void
    {
        $data = ['action' => $action, 'body' => $body];

        // a small fix sent back after approval: the SMM's approval is final (no Customer step)
        $final = $content->task->item->calendar->client->is_internal || $content->minor_fix;

        DB::transaction(function () use ($request, $content, $data, $final) {
            $content->update(['status' => match ($data['action']) {
                // after the SMM the Customer gives final approval; internal brands have no Customer step
                'approved' => $final ? ContentStatus::Approved : ContentStatus::ClientReview,
                'revision' => ContentStatus::RevisionRequired,
                'rejected' => ContentStatus::Rejected,
            }] + ($data['action'] === 'revision' ? [] : ['minor_fix' => false]));
            $this->log($request, $content, $data['action'], $data['body'] ?? null);
        });

        $url = route('contents.show', $content);
        $label = ['approved' => $final ? 'Approved' : 'Approved by SMM, now with the Customer', 'revision' => 'Revision required', 'rejected' => 'Rejected'][$data['action']];
        Notify::send([$content->task->assignee], "Content: $label", $this->title($content).($data['body'] ? ' — '.$data['body'] : ''), $url);
        Notify::send(Notify::mentioned($data['body'] ?? null)->reject->isSalesExecutive(), 'You were mentioned', $request->user()->name.': '.$data['body'], $url);
        if ($notifyCustomers && $data['action'] === 'approved' && ! $final) {
            Notify::send($this->customers($content), 'Content ready for your approval', $this->title($content).' is ready for your approval.', $url);
        }
    }

    /** Customer final review: Approve or Revision (comment required) */
    public function customerReview(Request $request, Content $content): RedirectResponse
    {
        // Already reviewed (double tap, or an old tab) on their own brand: a popup instead of a 403 page.
        // After a Revision the post is hidden from the Customer, so they go to the list, not the post.
        $user = $request->user();
        if ($content->status !== ContentStatus::ClientReview && $user->role === Role::Client
            && $user->client_id === $content->task->item->calendar->client_id) {
            return redirect()->route('contents.index')->with('popup', 'This post was already reviewed. Your answer is saved.');
        }
        Gate::authorize('customerReview', $content);

        $data = $request->validate([
            'action' => ['required', Rule::in(['approved', 'revision'])],
            'body' => ['required_if:action,revision', 'nullable', 'string', 'max:5000'],
        ], ['body.required_if' => 'A comment is required for a revision.']);

        $this->customerDecision($request, $content, $data['action'], $data['body'] ?? null);

        return back()->with('status', 'Thank you! Your review has been saved.');
    }

    private function customerDecision(Request $request, Content $content, string $action, ?string $body): void
    {
        $data = ['action' => $action, 'body' => $body];

        DB::transaction(function () use ($request, $content, $data) {
            $approved = $data['action'] === 'approved';
            $content->update(['status' => $approved ? ContentStatus::Approved : ContentStatus::RevisionRequired]);
            $this->log($request, $content, $approved ? 'customer_approved' : 'customer_revision', $data['body'] ?? null);
            if ($approved) {
                PointEntry::forApprovedContent($content);
            }
        });

        $title = $data['action'] === 'approved' ? 'Customer approved' : 'Customer requested changes';
        Notify::send([$content->task->assignee, $content->approver], $title,
            $this->title($content).($data['body'] ? ' — '.$data['body'] : ''), route('contents.show', $content));
    }

    private function customers(Content $content)
    {
        return User::where('role', Role::Client)->where('client_id', $content->task->item->calendar->client_id)->get();
    }

    /** Plain comment: slide number on carousels, timestamp (m:ss) on reels */
    public function comment(Request $request, Content $content): RedirectResponse
    {
        Gate::authorize('comment', $content);

        $data = $request->validate([
            'body' => ['required', 'string', 'max:5000'],
            'version' => ['required', 'integer', Rule::exists('content_versions', 'number')->where('content_id', $content->id)],
            'slide' => ['nullable', 'integer', 'min:1', 'max:10'],
            'at' => ['nullable', 'regex:/^\d{1,3}:[0-5]\d$/'],
        ], ['at.regex' => 'Use the m:ss format for timestamps, e.g. 0:15']);

        $at = null;
        if (! empty($data['at'])) {
            [$m, $s] = explode(':', $data['at']);
            $at = (int) $m * 60 + (int) $s;
        }

        $content->comments()->create([
            'content_version_id' => $content->versions()->where('number', $data['version'])->value('id'),
            'user_id' => $request->user()->id,
            'body' => $data['body'],
            'slide' => $data['slide'] ?? null,
            'at_seconds' => $at,
        ]);

        $url = route('contents.show', [$content, 'v' => $data['version']]);
        $mentioned = Notify::mentioned($data['body'])->reject->isSalesExecutive(); // Sales cannot open posts
        Notify::send($mentioned, 'You were mentioned', $request->user()->name.' ('.$this->title($content).'): '.$data['body'], $url);
        // Also tell the member + approver (skip anyone already mentioned)
        Notify::send(
            collect([$content->task->assignee, $content->approver])->reject(fn ($u) => $mentioned->contains('id', $u->id)),
            'New comment', $request->user()->name.' ('.$this->title($content).'): '.$data['body'], $url);

        return redirect()->route('contents.show', [$content, 'v' => $data['version']])->with('status', 'Comment added.');
    }

    /** "Fixed" checklist: the member marks (or unmarks) a revision/comment as fixed */
    public function toggleFixed(Request $request, Content $content, ContentComment $comment): RedirectResponse
    {
        Gate::authorize('upload', [Content::class, $content->task]);
        abort_unless($comment->content_id === $content->id && $comment->isChecklistItem(), 404);

        $comment->update($comment->fixed_at
            ? ['fixed_at' => null, 'fixed_by' => null]
            : ['fixed_at' => now(), 'fixed_by' => $request->user()->id]);

        return back();
    }

    /** "Revision" on an approved / scheduled post: back to the Designer / Editor, then SMM and Customer again */
    public function reopen(Request $request, Content $content): RedirectResponse
    {
        Gate::authorize('reopen', $content);

        return $this->sendBackToCreator($request, $content, false);
    }

    /** "Send back for changes": a small fix (logo, number…); the SMM's approval of the new version is final */
    public function sendBack(Request $request, Content $content): RedirectResponse
    {
        Gate::authorize('sendBack', $content);

        return $this->sendBackToCreator($request, $content, true);
    }

    private function sendBackToCreator(Request $request, Content $content, bool $minor): RedirectResponse
    {
        $body = $request->validate(['body' => ['required', 'string', 'max:5000']],
            ['body.required' => 'Write what needs to change.'])['body'];
        $isCustomer = $request->user()->role === Role::Client;

        DB::transaction(function () use ($request, $content, $minor, $body, $isCustomer) {
            // the old files must not go out: drop the scheduled (or failed) Facebook / Instagram posts
            MetaPost::where('content_id', $content->id)->whereIn('status', ['queued', 'failed'])->delete();
            $content->update(['status' => ContentStatus::RevisionRequired, 'minor_fix' => $minor]);
            $this->log($request, $content, $minor ? 'small_fix' : ($isCustomer ? 'customer_revision' : 'revision'), $body);
        });

        $url = route('contents.show', $content);
        Notify::send([$content->task->assignee], $minor ? 'Small fix needed' : 'Revision required',
            $this->title($content).' — '.$body, $url);
        if ($isCustomer) {
            Notify::send([$content->approver], 'Customer requested changes', $this->title($content).' — '.$body, $url);
        }

        if ($isCustomer) { // the post is hidden from the Customer until the new version is ready
            return redirect()->route('contents.index')->with('popup', 'Thank you! The team will send you a new version.');
        }

        return back()->with('status', $minor
            ? 'Sent back for the fix. Its schedule is cancelled; after the new version your approval is final.'
            : 'Sent back for revision. Its schedule is cancelled.');
    }

    /** Approved => Scheduled => Published (manual buttons) */
    public function markStatus(Request $request, Content $content): RedirectResponse
    {
        Gate::authorize('markStatus', $content);

        $next = $content->status === ContentStatus::Approved ? ContentStatus::Scheduled : ContentStatus::Published;
        if ($next === ContentStatus::Scheduled && ! $content->hasCaption()) {
            return back()->with('status', 'Add the caption first: a post without a caption cannot be scheduled.');
        }
        $content->update(['status' => $next]);
        $this->log($request, $content, $next->value, null);

        return back()->with('status', 'Status: '.$next->label());
    }

    /** Serve a private file after login + permission check (video seeking works) */
    public function media(ContentMedia $media): Response
    {
        Gate::authorize('view', $media->version->content);

        return FileStore::respond($media->disk, $media->path);
    }

    /** Download with a clean name: "acme-2026-11-05-carousel-slide-2.jpg" */
    public function download(ContentMedia $media): Response
    {
        $content = $media->version->content;
        Gate::authorize('view', $content);

        return FileStore::respond($media->disk, $media->path, $this->fileName($content, $media));
    }

    /** "Download all": one ZIP of a version's files (browsers block several downloads at once, phones keep only one) */
    public function downloadAll(Request $request, Content $content): BinaryFileResponse
    {
        Gate::authorize('view', $content);
        $version = $content->versions()->where('number', $request->integer('v', $content->current_version))->with('media')->firstOrFail();

        $zipPath = tempnam(sys_get_temp_dir(), 'zip');
        $zip = new \ZipArchive;
        $zip->open($zipPath, \ZipArchive::OVERWRITE);
        foreach ($version->media as $media) {
            $name = $this->fileName($content, $media);
            $zip->addFile(FileStore::localPath($media->disk, $media->path), $name);
            $zip->setCompressionName($name, \ZipArchive::CM_STORE); // photos/videos are compressed already: just store, fast
        }
        $zip->close();

        return response()->download($zipPath, $this->baseName($content).'-v'.$version->number.'.zip')->deleteFileAfterSend();
    }

    /** acme-2026-11-10-carousel */
    private static function baseName(Content $content): string
    {
        $item = $content->task->item;

        return Str::slug($item->calendar->client->name).'-'.$item->post_date->format('Y-m-d').'-'.$content->type()->value;
    }

    /** acme-2026-11-10-carousel-slide-2.jpg */
    public static function fileName(Content $content, ContentMedia $media): string
    {
        $part = match ($media->kind) {
            'image' => $content->type() === PostType::Carousel ? 'slide-'.$media->sort_order : 'image',
            default => $media->kind, // video / cover
        };

        return self::baseName($content).'-'.$part.'.'.pathinfo($media->path, PATHINFO_EXTENSION);
    }

    /** "Instagram Reel · Acme · 05 Nov" */
    private function title(Content $content): string
    {
        $item = $content->task->item;

        return $content->typeLabel().' · '.$item->calendar->client->name.' · '.$item->post_date->format('d M');
    }

    /** Wrong file? Before review the uploader swaps the files of the current version (same V number) */
    public function replace(Request $request, Content $content): RedirectResponse
    {
        Gate::authorize('replace', $content);

        $request->validate($this->versionRules($content->type()));
        $version = $content->versions()->where('number', $content->current_version)->firstOrFail();
        $oldMedia = $version->media()->get();

        DB::transaction(function () use ($request, $content, $version) {
            $version->media()->delete();
            $this->storeMedia($request, $content, $version, 'replaced');
        });
        FileStore::deleteMedia($oldMedia); // only after the new files are safely saved

        Notify::send([$content->approver], 'Files replaced', $this->title($content).': V'.$version->number.' files were replaced before review.', route('contents.show', $content));

        return back()->with('status', 'Files replaced.');
    }

    /** SMM sets caption + hashtags on the latest version (Designers/Editors only upload files) */
    public function updateCaption(Request $request, Content $content): RedirectResponse
    {
        Gate::authorize('editCaption', $content);

        $data = $request->validate([
            'caption' => ['nullable', 'string', 'max:5000'],
            'hashtags' => ['nullable', 'string', 'max:2000'],
        ]);
        $content->versions()->where('number', $content->current_version)->update($data);

        return back()->with('status', 'Caption and hashtags saved.');
    }

    /** AI draft of caption + hashtags: fills the form only, the SMM checks and saves */
    public function aiCaption(Request $request, Content $content): RedirectResponse
    {
        Gate::authorize('editCaption', $content);
        if (! config('services.groq.key')) {
            return back()->with('status', 'AI captions are not set up yet (GROQ_API_KEY in the server .env).');
        }
        $languages = $content->task->item->calendar->client->captionLanguages();
        $language = $request->validate(['language' => ['nullable', Rule::in($languages)]])['language'] ?? $languages[0];

        try {
            $draft = CaptionAi::generate($content, $language);
        } catch (\Throwable $e) {
            report($e);

            return back()->with('status', 'AI could not write a caption: '.Str::limit($e->getMessage(), 200));
        }

        return back()->withInput($draft)->with('status', 'AI caption ready. Check it, edit if needed, then Save caption.');
    }

    /** The brand's SMM handles its posts start to end: brand SMM (the calendar's creator first), else the creator, else any SMM (Admin last) */
    private function defaultApprover(Task $task): ?int
    {
        $approvers = User::withPermission(Permission::ApproveContent);
        $calendar = $task->item->calendar;
        $brandTeam = DB::table('client_user')->where('client_id', $calendar->client_id)->pluck('user_id');
        $brandSmms = $approvers->filter(fn ($u) => $u->role === Role::SocialMediaManager && $brandTeam->contains($u->id));

        return $brandSmms->firstWhere('id', $calendar->created_by)?->id
            ?? $brandSmms->first()?->id
            ?? $approvers->firstWhere('id', $calendar->created_by)?->id
            ?? $approvers->firstWhere('role', Role::SocialMediaManager)?->id
            ?? $approvers->first()?->id;
    }

    private function versionRules(PostType $type): array
    {
        $image = ['image', 'mimes:jpg,jpeg,png,webp', 'max:10240']; // 10 MB

        return [
            ...match ($type) {
                PostType::Post => ['images' => ['required', 'array', 'size:1'], 'images.*' => $image],
                PostType::Carousel => ['images' => ['required', 'array', 'min:2', 'max:10'], 'images.*' => $image],
                PostType::Reel => [
                    'video' => ['required', 'file', 'mimetypes:video/mp4,video/quicktime', 'max:'.config('filesystems.max_upload_mb') * 1024], // MAX_UPLOAD_MB
                    'cover' => ['nullable', ...$image], // optional reel cover
                ],
            },
        ];
    }

    private function storeVersion(Request $request, Content $content, int $number, array $data): void
    {
        $version = $content->versions()->create([
            'number' => $number,
            'caption' => $data['caption'] ?? null,
            'hashtags' => $data['hashtags'] ?? null,
            'submitted_by' => $request->user()->id,
        ]);

        $this->storeMedia($request, $content, $version, 'submitted');
    }

    /** Save the uploaded files on a version (cover is optional for reels) */
    private function storeMedia(Request $request, Content $content, ContentVersion $version, string $action): void
    {
        $dir = "contents/{$content->id}/v{$version->number}";
        // Browsers do not keep the pick order (Windows puts the last-clicked file first): slides go by file name, 1, 2 ... 10
        $images = $request->file('images') ?? [];
        usort($images, fn ($a, $b) => strnatcasecmp($a->getClientOriginalName(), $b->getClientOriginalName()));
        $files = $content->type() === PostType::Reel
            ? array_filter([['video', $request->file('video')], ['cover', $request->file('cover')]], fn ($f) => $f[1])
            : array_map(fn ($f) => ['image', $f], $images);

        $stored = [];
        try {
            foreach (array_values($files) as $i => [$kind, $file]) {
                $stored[] = $path = $file->store($dir, 'local');
                $version->media()->create([
                    'kind' => $kind,
                    'path' => $path,
                    'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
                    'sort_order' => $i + 1,
                ]);
            }
            $this->log($request, $content, $action, null, $version->id);
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($stored); // remove files together with the DB rollback
            throw $e;
        }
    }

    private function log(Request $request, Content $content, string $action, ?string $body, ?int $versionId = null): void
    {
        $content->comments()->create([
            'content_version_id' => $versionId ?? $content->versions()->where('number', $content->current_version)->value('id'),
            'user_id' => $request->user()->id,
            'action' => $action,
            'body' => $body,
        ]);
    }
}
