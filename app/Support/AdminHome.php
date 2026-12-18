<?php

namespace App\Support;

use App\Enums\CalendarStatus;
use App\Enums\ContentStatus;
use App\Models\Attendance;
use App\Models\Calendar;
use App\Models\Content;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\Payment;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Collection;

/** The Admin's Home: money, follow-ups and late work on top, what needs the Admin, the team today, unpaid bills */
class AdminHome
{
    public static function data(User $admin): array
    {
        // Sent, not paid and not moved into a later bill: the oldest due date first
        $bills = Invoice::with('client', 'payments')->whereNotNull('sent_at')->whereNull('paid_at')->whereNull('carried_to_id')
            ->orderBy('due_date')->orderBy('id')->get()->filter(fn ($b) => $b->open() > 0)->values();
        $late = Task::with('item.calendar.client')->where('status', 'pending')->whereDate('deadline', '<', today())->get();

        // Same leads as the Follow-ups badge in the menu
        $followUps = fn () => Lead::primary()->whereIn('status', Lead::OPEN);

        return [
            'bills' => $bills,
            'pending' => $bills->sum(fn ($b) => $b->open()),
            'overdue' => $bills->filter(fn ($b) => $b->due_date->lt(today()))->count(),
            'received' => (int) Payment::where('date', '>=', now()->startOfMonth()->toDateString())->sum('amount'),
            'missed' => $followUps()->where('next_follow_up_at', '<', today())->count(),
            'dueToday' => $followUps()->whereBetween('next_follow_up_at', [today(), today()->endOfDay()])->count(),
            'late' => $late->count(),
            'needs' => self::needs($late),
            'team' => self::team($admin),
        ];
    }

    /** "Needs you today": only what is pending; [label, detail, count, badge colour, url] */
    private static function needs(Collection $late): array
    {
        $calendars = fn (CalendarStatus $status) => Calendar::with('client')->where('status', $status)->orderBy('month')->get();
        $posts = fn (array $statuses) => Content::with('task.item.calendar.client')->whereIn('status', $statuses)->oldest('updated_at')->get();
        $ofPost = fn ($c) => $c->task?->item?->calendar?->client?->name;

        $toApprove = $calendars(CalendarStatus::Submitted);
        $toReview = $posts([ContentStatus::Submitted, ContentStatus::Resubmitted]);
        $ready = $posts([ContentStatus::Approved]);
        $unassigned = Lead::primary()->whereIn('status', Lead::OPEN)->whereNull('assigned_to')->latest('id')->get();
        $unsent = Invoice::with('client')->whereNull('sent_at')->latest('invoice_date')->get();
        $customerPosts = $posts([ContentStatus::ClientReview]);
        $customerCalendars = $calendars(CalendarStatus::ApproverApproved);

        $you = 'bg-accent-100 text-accent-600';
        $wait = 'bg-gray-100 text-gray-700';

        return array_values(array_filter([
            ['Late tasks', self::names($late->map(fn ($t) => $t->item?->calendar?->client?->name)), $late->count(), 'bg-red-100 text-red-800', route('tasks.index')],
            ['Calendars to approve', self::names($toApprove->pluck('client.name')), $toApprove->count(), $you,
                route('calendars.index', ['status' => CalendarStatus::Submitted->value, 'month' => 'all'])],
            ['Posts to review', self::names($toReview->map($ofPost)), $toReview->count(), $you, route('contents.index')],
            ['Leads without a person', self::names($unassigned->pluck('name')), $unassigned->count(), $you, route('crm.leads.index', ['assignee' => 'none'])],
            ['Bills not sent yet', self::names($unsent->pluck('client.name')), $unsent->count(), $you,
                route('admin.billing.index', ['month' => $unsent->first()?->invoice_date->format('Y-m')])],
            ['Posts approved, not scheduled', self::names($ready->map($ofPost)), $ready->count(), $you,
                route('contents.index', ['status' => ContentStatus::Approved->value])],
            ['Posts waiting for the customer', self::names($customerPosts->map($ofPost)), $customerPosts->count(), $wait,
                route('contents.index', ['status' => ContentStatus::ClientReview->value])],
            ['Calendars waiting for the customer', self::names($customerCalendars->pluck('client.name')), $customerCalendars->count(), $wait,
                route('calendars.index', ['status' => CalendarStatus::ApproverApproved->value, 'month' => 'all'])],
        ], fn ($row) => $row[2] > 0));
    }

    /** "Acme, Beta, Gamma +2" */
    private static function names(Collection $names): string
    {
        $names = $names->filter()->unique()->values();

        return $names->take(3)->implode(', ').($names->count() > 3 ? ' +'.($names->count() - 3) : '');
    }

    /** Everyone but the Admin: today's check-in and their open tasks; people not in yet first (no "not in" on Sundays) */
    private static function team(User $admin): array
    {
        $days = Attendance::whereDate('date', today())->get()->keyBy('user_id');
        $tasks = Task::where('status', 'pending')->get(['assigned_to', 'deadline'])->groupBy('assigned_to');
        $out = fn (string $text, string $tone, int $order) => compact('text', 'tone', 'order');

        return User::staff()->where('id', '!=', $admin->id)->map(function (User $u) use ($days, $tasks, $out) {
            $day = $days[$u->id] ?? null;
            $mine = $tasks[$u->id] ?? collect();

            return [
                'user' => $u,
                'state' => match (true) {
                    $day?->status === 'leave' => $out('On leave', 'bg-gray-100 text-gray-700', 1),
                    (bool) $day?->check_out_at => $out('Out '.$day->check_out_at->format('h:i A'), 'bg-gray-100 text-gray-700', 2),
                    (bool) $day?->check_in_at => $out('In '.$day->check_in_at->format('h:i A').($day->status === 'half_day' ? ' · half day' : ''), 'bg-green-100 text-green-800', 2),
                    $day?->status === 'half_day' => $out('Half day', 'bg-gray-100 text-gray-700', 1),
                    (bool) $day => $out('Present', 'bg-green-100 text-green-800', 2),
                    today()->isSunday() => $out('Sunday off', 'bg-gray-100 text-gray-700', 1),
                    default => $out('Not in yet', 'bg-red-100 text-red-800', 0),
                },
                'pending' => $mine->count(),
                'late' => $mine->filter(fn ($t) => $t->deadline->lt(today()))->count(),
            ];
        })->sortBy(fn ($r) => [$r['state']['order'], $r['user']->name])->values()->all();
    }
}
