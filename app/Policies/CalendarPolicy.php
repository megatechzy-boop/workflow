<?php

namespace App\Policies;

use App\Enums\CalendarStatus;
use App\Enums\Permission;
use App\Enums\Role;
use App\Models\Calendar;
use App\Models\User;

class CalendarPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Calendar $calendar): bool
    {
        if ($user->role === Role::Client) {
            // Customers only see their own calendar, and only after submission
            return $user->client_id === $calendar->client_id
                && in_array($calendar->status, [CalendarStatus::ApproverApproved, CalendarStatus::ClientApproved], true);
        }
        if (! $user->canSeeBrand($calendar->client_id)) {
            return false; // Social Media Manager: only their brands
        }
        // Drafts: only the creator, Admin and Ops Manager
        // (a Designer / Editor with a task in it keeps seeing the own rows: the calendar came back for other rows)
        if ($calendar->status === CalendarStatus::Draft && ! $user->seesAllDrafts() && $calendar->created_by !== $user->id && ! $user->seesOnlyOwnRows()) {
            return false;
        }
        if ($user->seesOnlyOwnRows()) {
            return $calendar->items()->whereHas('task', fn ($q) => $q->where('assigned_to', $user->id))->exists();
        }

        return true;
    }

    /** Users with the calendar permission (default: SMM, Ops Manager) */
    public function create(User $user): bool
    {
        return $user->hasPermission(Permission::ManageCalendars);
    }

    public function update(User $user, Calendar $calendar): bool
    {
        return $user->hasPermission(Permission::ManageCalendars) && $calendar->status === CalendarStatus::Draft;
    }

    /** Draft without any task: whoever may edit it. Else Admin only, and never once a post of it is published */
    public function delete(User $user, Calendar $calendar): bool
    {
        if ($this->update($user, $calendar) && ! $calendar->items()->has('task')->exists()) {
            return true;
        }

        return $user->isAdmin() && ! self::hasPublished($calendar);
    }

    /** A post of this calendar is Published, or live on Facebook / Instagram */
    public static function hasPublished(Calendar $calendar): bool
    {
        $contents = \App\Models\Content::whereHas('task.item', fn ($q) => $q->where('calendar_id', $calendar->id));

        return (clone $contents)->where('status', \App\Enums\ContentStatus::Published)->exists()
            || \App\Models\MetaPost::whereIn('content_id', $contents->select('id'))->whereIn('status', ['done', 'processing'])->exists();
    }

    public function submit(User $user, Calendar $calendar): bool
    {
        return $this->update($user, $calendar) && $calendar->items()->exists();
    }

    /** Assign Designers/Editors to the posts the Customer approved (some rows may still be open) */
    public function assign(User $user, Calendar $calendar): bool
    {
        return $user->hasPermission(Permission::AssignTasks) && ($calendar->status === CalendarStatus::ClientApproved
            || ($calendar->status === CalendarStatus::ApproverApproved && $calendar->items()->where('client_status', 'approved')->exists()));
    }

    /** Ops step: the whole calendar (approve calendar permission) */
    public function review(User $user, Calendar $calendar): bool
    {
        return $calendar->status === CalendarStatus::Submitted && $user->hasPermission(Permission::ApproveCalendar);
    }

    /** Customer step: the brand's Customer checks every row separately */
    public function reviewItems(User $user, Calendar $calendar): bool
    {
        return $calendar->status === CalendarStatus::ApproverApproved
            && $user->role === Role::Client && $user->client_id === $calendar->client_id;
    }

    /** Approved calendar: the Customer approves the Reels kept for later once the video is there */
    public function approveLater(User $user, Calendar $calendar): bool
    {
        return $calendar->status === CalendarStatus::ClientApproved
            && $user->role === Role::Client && $user->client_id === $calendar->client_id;
    }
}
