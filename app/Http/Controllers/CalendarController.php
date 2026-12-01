<?php

namespace App\Http\Controllers;

use App\Enums\CalendarStatus;
use App\Enums\ContentStatus;
use App\Enums\PostType;
use App\Enums\Role;
use App\Models\Calendar;
use App\Models\CalendarItem;
use App\Models\Client;
use App\Enums\Permission;
use App\Models\Task;
use App\Models\User;
use App\Support\Notify;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class CalendarController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        $isCustomer = $user->role === Role::Client;

        $base = Calendar::query()
            // Customers only see their own calendars, after submission
            ->when($isCustomer, fn ($q) => $q
                ->where('client_id', $user->client_id)
                ->whereIn('status', [CalendarStatus::ApproverApproved, CalendarStatus::ClientApproved]))
            ->tap(User::draftFilter($user))
            // Social Media Manager with brands: only those brands
            ->when($user->brandLimit(), fn ($q, $ids) => $q->whereIn('client_id', $ids))
            // Designers/Editors: only calendars with a post assigned to them
            ->when($user->seesOnlyOwnRows(), fn ($q) => $q->whereHas('items.task', fn ($t) => $t->where('assigned_to', $user->id)))
            ->when($request->client_id, fn ($q, $id) => $q->where('client_id', $id))
            ->when($request->status, fn ($q, $s) => $q->where('status', $s));

        // Month tabs: count per month + a dot where a calendar still waits for someone
        $waiting = $isCustomer ? [CalendarStatus::ApproverApproved->value] : [CalendarStatus::Submitted->value, CalendarStatus::ApproverApproved->value];
        $months = (clone $base)->get(['month', 'status'])
            ->groupBy(fn ($c) => $c->month->format('Y-m'))
            ->map(fn ($group, $key) => ['key' => $key, 'label' => $group->first()->month->format('M Y'), 'count' => $group->count(),
                'waiting' => $group->contains(fn ($c) => in_array($c->status->value, $waiting, true))])
            ->sortKeysDesc();

        // default tab: the coming month (planning), else this month, else the newest one
        $month = $request->query('month');
        if (! $month || ($month !== 'all' && ! $months->has($month))) {
            $month = collect([now()->addMonthNoOverflow()->format('Y-m'), now()->format('Y-m')])->first(fn ($m) => $months->has($m))
                ?? $months->keys()->first() ?? 'all';
        }

        // tabs: last, this, next and the one after (when they have calendars); every other month sits in a dropdown
        $near = collect([-1, 0, 1, 2])->map(fn ($n) => now()->startOfMonth()->addMonthsNoOverflow($n)->format('Y-m'))->filter(fn ($m) => $months->has($m));
        if ($near->isEmpty()) {
            $near = $months->keys()->take(3); // nothing around today: the newest months
        }
        $tabs = $months->only($near->all());
        $older = $months->except($near->all());

        $calendars = $base->with('client', 'items:id,calendar_id,post_types,client_status,is_quick')->withCount('items')
            ->when($month !== 'all', fn ($q) => $q->whereBetween('month', [Carbon::parse($month.'-01')->startOfDay(), Carbon::parse($month.'-01')->endOfMonth()]))
            ->orderByDesc('month')->orderBy('id')
            ->paginate(20)
            ->withQueryString();

        return view('calendars.index', [
            'calendars' => $calendars,
            'months' => $months,
            'tabs' => $tabs,
            'older' => $older,
            'month' => $month,
            'clients' => $isCustomer ? collect() : Client::orderBy('name')->when($user->brandLimit(), fn ($q, $ids) => $q->whereIn('id', $ids))->get(),
            'statuses' => CalendarStatus::cases(),
        ]);
    }

    public function create(): View
    {
        Gate::authorize('create', Calendar::class);

        $user = request()->user();

        return view('calendars.create', ['clients' => Client::where('is_active', true)->orderBy('name')->when($user->brandLimit(), fn ($q, $ids) => $q->whereIn('id', $ids))->get()]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', Calendar::class);

        $data = $request->validate([
            'client_id' => ['required', 'exists:clients,id', Rule::in($request->user()->brandLimit() ?? Client::pluck('id')->all())],
            'month' => ['required', 'date_format:Y-m'],
        ]);
        $month = Carbon::createFromFormat('Y-m-d', $data['month'].'-01')->startOfDay();

        $exists = Calendar::where('client_id', $data['client_id'])->whereDate('month', $month)->first();
        if ($exists) {
            return redirect()->route('calendars.show', $exists)->with('status', 'This brand already has a calendar for this month.');
        }

        $calendar = Calendar::create([
            'client_id' => $data['client_id'],
            'month' => $month,
            'created_by' => $request->user()->id,
        ]);

        return redirect()->route('calendars.show', $calendar)->with('status', 'Calendar created. Now add posts.');
    }

    public function show(Calendar $calendar): View|RedirectResponse
    {
        // Not allowed: back to the list with a popup that says why (instead of a 403 page)
        if (Gate::denies('view', $calendar)) {
            $user = request()->user();
            $why = match (true) {
                $calendar->status === CalendarStatus::Draft && $user->role !== Role::Client => 'This calendar is still a draft. Only the person who made it, Admin and Ops Manager can open it.',
                $user->seesOnlyOwnRows() => 'You have no posts in this calendar. You can open calendars that have a post assigned to you.',
                default => 'You cannot open this calendar.',
            };

            return redirect()->route('calendars.index')->with('popup', $why);
        }

        $calendar->load(['client.package', 'creator', 'items.task.assignee', 'items.task.contents:id,task_id,status', 'items.assets', 'reviews.user']);
        $user = request()->user();
        $label = [$calendar->statusLabel(), $calendar->statusColor()]; // from all rows
        if ($user->seesOnlyOwnRows()) {
            $calendar->setRelation('items', $calendar->items->filter(fn ($i) => $i->task?->assigned_to === $user->id)->values());
        }
        // Task columns: on (partially) approved calendars, for everyone except Customers
        $showTasks = $user->role !== Role::Client && ($calendar->status === CalendarStatus::ClientApproved
            || $calendar->items->contains(fn ($i) => $i->task || ($i->client_status === 'approved' && $calendar->status === CalendarStatus::ApproverApproved)));

        return view('calendars.show', [
            'calendar' => $calendar,
            'label' => $label,
            'showTasks' => $showTasks,
            ...$this->rowFilters($calendar, $showTasks, $user),
            // All Designers/Editors; the view filters them per post format
            'members' => $user->can('assign', $calendar) ? User::creators() : collect(),
        ]);
    }

    /** Row filters on a calendar: format, Customer check, work stage and (team) assignee; Sr. No. keeps the row's place */
    private function rowFilters(Calendar $calendar, bool $showTasks, User $user): array
    {
        $items = $calendar->items;
        $work = ['no_task' => 'No task yet', 'not_started' => 'Not started', 'with_smm' => 'Files uploaded (SMM to check)',
            'changes' => 'Changes asked', 'with_customer' => 'With Customer', 'approved' => 'Approved', 'scheduled' => 'Scheduled', 'published' => 'Published'];
        $stage = fn (CalendarItem $i) => ! $i->task ? ['no_task'] : ($i->task->contents->isEmpty() ? ['not_started'] : $i->task->contents->map(fn ($c) => match ($c->status) {
            ContentStatus::Submitted, ContentStatus::Resubmitted => 'with_smm',
            ContentStatus::RevisionRequired, ContentStatus::Rejected => 'changes',
            ContentStatus::ClientReview => 'with_customer',
            ContentStatus::Approved => 'approved',
            ContentStatus::Scheduled => 'scheduled',
            ContentStatus::Published => 'published',
        })->all());
        $options = [
            'format' => collect(PostType::cases())->filter(fn ($t) => $items->contains(fn ($i) => in_array($t, $i->formats(), true)))->mapWithKeys(fn ($t) => [$t->value => $t->label()])->all(),
            'check' => array_filter(['waiting' => 'Waiting for Customer', 'approved' => 'Approved', 'revision' => 'Revision', 'later' => 'Video later'],
                fn ($k) => $items->contains(fn ($i) => ($i->client_status ?? 'waiting') === $k), ARRAY_FILTER_USE_KEY),
            'work' => $showTasks ? array_filter($work, fn ($k) => $items->contains(fn ($i) => in_array($k, $stage($i), true)), ARRAY_FILTER_USE_KEY) : [],
            'person' => $showTasks && ! $user->seesOnlyOwnRows() ? $items->pluck('task.assignee')->filter()->unique('id')->sortBy('name')->mapWithKeys(fn ($u) => [$u->id => $u->name])->all() : [],
        ];
        $picked = collect(request()->only(array_keys($options)))->filter(fn ($v, $k) => is_string($v) && array_key_exists($v, $options[$k]));

        $srNo = $items->values()->mapWithKeys(fn ($i, $n) => [$i->id => $n + 1]);
        $rows = $items->filter(fn (CalendarItem $i) => (! $picked->has('format') || in_array(PostType::from($picked['format']), $i->formats(), true))
            && (! $picked->has('check') || ($i->client_status ?? 'waiting') === $picked['check'])
            && (! $picked->has('work') || in_array($picked['work'], $stage($i), true))
            && (! $picked->has('person') || (string) $i->task?->assigned_to === $picked['person']))->values();

        return ['rows' => $rows, 'srNo' => $srNo, 'filterOptions' => $options, 'filters' => $picked->all()];
    }

    public function destroy(Calendar $calendar): RedirectResponse
    {
        Gate::authorize('delete', $calendar);

        // tasks, posts, versions and FB / IG queue go with the rows (cascade); uploaded files and unsent Google posts are removed here
        $contentIds = \App\Models\Content::whereHas('task.item', fn ($q) => $q->where('calendar_id', $calendar->id))->pluck('id');
        $files = \App\Models\ContentMedia::whereHas('version', fn ($q) => $q->whereIn('content_id', $contentIds))->pluck('path');
        DB::transaction(function () use ($calendar, $contentIds) {
            \App\Models\GbpPost::whereIn('content_id', $contentIds)->where('status', '!=', 'published')->delete();
            $calendar->delete();
        });
        \Illuminate\Support\Facades\Storage::disk('local')->delete($files->flatMap(fn ($p) => [$p, $p.'.jpg'])->all()); // + the JPEG copy made for Instagram

        return redirect()->route('calendars.index')->with('status', 'Calendar deleted.');
    }

    public function submit(Request $request, Calendar $calendar): RedirectResponse
    {
        Gate::authorize('submit', $calendar);

        // Tasks, deadlines and the schedule all need a date
        $undated = $calendar->items()->whereNull('post_date')->count();
        if ($undated) {
            return back()->with('status', "Add a date to {$undated} ".Str::plural('row', $undated).' before submitting.');
        }

        // First the Admin/Ops Manager approves, then the Customer
        DB::transaction(function () use ($request, $calendar) {
            $calendar->update(['status' => CalendarStatus::Submitted]);
            $calendar->reviews()->create(['user_id' => $request->user()->id, 'action' => 'submitted']);
        });

        Notify::send(User::withPermission(Permission::ApproveCalendar, $calendar->client_id), 'Calendar needs approval',
            $this->name($calendar).' calendar is waiting for your review.', route('calendars.show', $calendar));

        return back()->with('status', 'Calendar sent to the Ops Manager.');
    }

    /** The Ops Manager approves or sends back the whole calendar */
    public function review(Request $request, Calendar $calendar): RedirectResponse
    {
        Gate::authorize('review', $calendar);

        $data = $request->validate([
            'action' => ['required', Rule::in(['approved', 'revision'])],
            'comment' => ['required_if:action,revision', 'nullable', 'string', 'max:5000'],
        ], ['comment.required_if' => 'A comment is required for a revision.']);

        $approved = $data['action'] === 'approved';
        // Internal brand (no Customer): the Ops Manager's approval is final, tasks get assigned right away
        $internal = $calendar->client->is_internal;
        // Came back for a row that was then removed: the Customer has already answered every row that is left
        $rows = $calendar->items()->where('is_quick', false)->get();
        $answered = $rows->isNotEmpty() && $rows->every(fn ($i) => in_array($i->client_status, ['approved', 'later'], true));
        $next = match (true) {
            ! $approved => CalendarStatus::Draft,
            $internal, $answered => CalendarStatus::ClientApproved,
            default => CalendarStatus::ApproverApproved,
        };
        $this->transition($request, $calendar, $next, $data['action'], $data['comment'] ?? null);

        return back()->with('status', match (true) {
            ! $approved => 'Sent back for revision.',
            $internal => 'Calendar approved (internal brand). Tasks assigned.',
            $answered => 'Calendar approved: the Customer had already approved every row.',
            default => 'Calendar sent to the Customer.',
        });
    }

    /**
     * The Customer checks every row; an approved row gets its task at once. Once all rows are checked:
     * all approved => calendar approved, any revision => back to the SMM (approved rows stay with the team).
     */
    public function reviewItem(Request $request, Calendar $calendar, CalendarItem $item): RedirectResponse
    {
        if ($item->client_status === 'later' && Gate::allows('approveLater', $calendar)) {
            $request->validate(['action' => ['required', Rule::in(['approved'])]]);

            return $this->approveLaterRows($request, $calendar, collect([$item]));
        }

        // Calendar already moved on (double tap, or an old tab): back to the list with a popup instead of a 403 page
        $user = $request->user();
        if ($calendar->status !== CalendarStatus::ApproverApproved && $user->role === Role::Client && $user->client_id === $calendar->client_id) {
            return redirect()->route('calendars.index')->with('popup', 'This calendar was already reviewed. Your answers are saved; the team will send it again if anything changes.');
        }
        Gate::authorize('reviewItems', $calendar);

        $data = $request->validate([
            'action' => ['required', Rule::in(['approved', 'revision', 'later'])],
            'comment' => ['required_if:action,revision', 'nullable', 'string', 'max:5000'],
        ], ['comment.required_if' => 'A comment is required for a revision.']);
        if ($data['action'] === 'later' && ! $item->isReel()) {
            throw ValidationException::withMessages(['action' => 'Only a Reel can wait for the video.']);
        }

        if ($item->isLocked() && $data['action'] !== 'approved') {
            return back()->with('popup', 'This row was already approved and the team has started on it. To change it, use "Need a change?" on its post, or tell the team in chat.');
        }

        $item->update(['client_status' => $data['action'], 'client_comment' => $data['comment'] ?? null]);

        return $this->afterRowReview($request, $calendar, 'Row marked '.['approved' => 'approved', 'revision' => 'for revision', 'later' => 'video later'][$data['action']]);
    }

    /** Customer ticks rows and approves them together (or approves ticked "Video later" Reels on an approved calendar) */
    public function reviewItemsBulk(Request $request, Calendar $calendar): RedirectResponse
    {
        $data = $request->validate(['ids' => ['required', 'array', 'max:200'], 'ids.*' => ['integer']]);
        $items = $calendar->items()->whereKey($data['ids'])->get(); // only this calendar's rows

        if (Gate::allows('approveLater', $calendar)) {
            return $this->approveLaterRows($request, $calendar, $items->where('client_status', 'later'));
        }
        Gate::authorize('reviewItems', $calendar);

        CalendarItem::whereKey($items->modelKeys())->update(['client_status' => 'approved', 'client_comment' => null]);

        return $this->afterRowReview($request, $calendar, $items->count().' row(s) approved');
    }

    /** Every row checked => approved (tasks made, "Video later" Reels wait) or, with any revision, back to the SMM */
    private function afterRowReview(Request $request, Calendar $calendar, string $done): RedirectResponse
    {
        $items = $calendar->items()->get();
        if ($items->whereNull('client_status')->isNotEmpty()) {
            $made = $this->assignApprovedRows($request, $calendar);

            return back()->with('status', $done.($made ? ". The team has started on $made row(s)" : '').'. Rows left: '.$items->whereNull('client_status')->count());
        }

        $revisions = $items->where('client_status', 'revision');
        if ($revisions->isEmpty()) {
            $this->transition($request, $calendar, CalendarStatus::ClientApproved, 'approved', null);
            $later = $items->where('client_status', 'later')->count();

            return back()->with('status', 'All rows checked! Calendar approved.'
                .($later ? " $later Reel(s) wait for the video: approve them here once the video is uploaded." : ''));
        }

        $this->assignApprovedRows($request, $calendar);
        $summary = $revisions->map(fn ($i) => $i->post_date->format('d M').': '.$i->client_comment)->implode("\n");
        $this->transition($request, $calendar, CalendarStatus::Draft, 'revision', $summary);

        // The calendar is a draft again, hidden from the Customer: send them to the list, not back to it
        return redirect()->route('calendars.index')->with('popup', 'Thank you! '.$revisions->count().' row(s) were sent back for changes. You will get the calendar again to check.');
    }

    /** Some rows approved, others still open: the approved ones get their tasks now. Returns how many. */
    private function assignApprovedRows(Request $request, Calendar $calendar): int
    {
        $tasks = DB::transaction(function () use ($request, $calendar) {
            Calendar::whereKey($calendar->id)->lockForUpdate()->first(); // two answers at the same moment

            return Task::autoAssign($calendar, $request->user()->id, approvedOnly: true);
        });
        if ($tasks) {
            $label = $calendar->fresh()->statusLabel();
            Notify::send(User::withPermission(Permission::AssignTasks, $calendar->client_id)->push($calendar->creator), 'Calendar partially approved',
                $this->name($calendar).': '.count($tasks)." task(s) were auto-assigned. $label.", route('calendars.show', $calendar), false);
            Task::notifyAssignees($tasks);
        }

        return count($tasks);
    }

    /** "Video later" Reels approved on an approved calendar: their tasks are made now */
    private function approveLaterRows(Request $request, Calendar $calendar, $items): RedirectResponse
    {
        if ($items->isEmpty()) {
            return back()->with('status', 'Nothing to approve.');
        }
        $tasks = DB::transaction(function () use ($request, $calendar, $items) {
            CalendarItem::whereKey($items->pluck('id'))->update(['client_status' => 'approved']); // one row comes as a plain collection

            return Task::autoAssign($calendar, $request->user()->id);
        });

        Notify::send(User::withPermission(Permission::AssignTasks, $calendar->client_id)->push($calendar->creator), 'Reel approved',
            $this->name($calendar).': the customer approved '.$items->count().' Reel(s) that waited for the video. '.count($tasks).' task(s) were auto-assigned.',
            route('calendars.show', $calendar));
        Task::notifyAssignees($tasks);

        return back()->with('status', $items->count().' Reel(s) approved. The team has started on them.');
    }

    /** Change status + history + (on approval) auto-assign + notifications */
    private function transition(Request $request, Calendar $calendar, CalendarStatus $next, string $action, ?string $comment): void
    {
        $autoTasks = DB::transaction(function () use ($request, $calendar, $next, $action, $comment) {
            Calendar::whereKey($calendar->id)->lockForUpdate()->first(); // two answers at the same moment
            $calendar->update(['status' => $next]);
            $calendar->reviews()->create(['user_id' => $request->user()->id, 'action' => $action, 'comment' => $comment]);

            // Customer approved => tasks are created automatically
            return $next === CalendarStatus::ClientApproved ? Task::autoAssign($calendar, $request->user()->id) : [];
        });

        $url = route('calendars.show', $calendar);
        $name = $this->name($calendar);
        match ($next) {
            CalendarStatus::Draft => Notify::send([$calendar->creator], 'Calendar needs changes', "$name:\n$comment", $url),
            CalendarStatus::ApproverApproved => $this->notifyCustomers($calendar),
            CalendarStatus::ClientApproved => Notify::send(
                User::withPermission(Permission::AssignTasks, $calendar->client_id)->push($calendar->creator),
                'Calendar approved', "$name was approved by the customer. ".count($autoTasks).' task(s) were auto-assigned; change them if needed.', $url),
            default => null,
        };
        Task::notifyAssignees($autoTasks);
    }

    private function notifyCustomers(Calendar $calendar): void
    {
        Notify::send(
            User::where('role', Role::Client)->where('client_id', $calendar->client_id)->get(),
            'Calendar ready for your approval', $this->name($calendar).' content calendar is ready for your review.',
            route('calendars.show', $calendar));
    }

    private function name(Calendar $calendar): string
    {
        return $calendar->client->name.' · '.$calendar->month->format('F Y');
    }
}
