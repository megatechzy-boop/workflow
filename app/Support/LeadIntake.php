<?php

namespace App\Support;

use App\Enums\Permission;
use App\Enums\Role;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * CRM step 3: every new lead comes in here (form by hand, website, later Excel / Meta ads / WhatsApp).
 * - New number: saved, assigned (the given person, else the active Sales Executive with the fewest open leads,
 *   else the Admin with the fewest), history + the owner is told.
 * - Number already a lead: saved as its duplicate (never deleted; the first lead's history says so), a Lost first lead
 *   opens again as New, and its owner is told. A lead added by hand is refused instead (see existing()).
 */
class LeadIntake
{
    /** The lead that already has this number (not a duplicate), or null */
    public static function existing(?string $phone): ?Lead
    {
        $key = \App\Models\MetaLead::phoneKey($phone);

        return $key ? Lead::where('phone_key', $key)->first() : null;
    }

    public static function capture(array $data, string $channel, ?User $by = null, ?User $assignTo = null): Lead
    {
        $lead = DB::transaction(fn () => Lead::create(array_merge($data, [
            'channel' => $channel, 'created_by' => $by?->id, 'status' => 'new',
        ])));

        if ($first = $lead->duplicateOf) {
            if ($first->status === 'lost') {
                $first->update(['status' => 'new', 'lost_at' => null]);
                $first->log('status_changed', 'Opened again: the same number enquired again', null, ['from' => 'lost', 'to' => 'new']);
            }
            $owner = $first->assignee ?? self::admins()->first();
            Notify::send([$owner], 'Lead enquired again', "{$first->name} enquired again via ".(Lead::CHANNELS[$channel] ?? $channel), route('crm.leads.show', $first));

            return $lead;
        }

        $lead->log('created', 'Lead added · '.(Lead::CHANNELS[$channel] ?? $channel), $by, ['channel' => $channel]);
        self::assign($lead, $assignTo ?? ($by && ! $by->isAdmin() ? $by : self::pickAssignee()), $by);

        return $lead;
    }

    /** Give the lead to someone: history + bell / push / email to them (not when they did it themselves) */
    public static function assign(Lead $lead, ?User $to, ?User $by = null): void
    {
        if (! $to || $lead->assigned_to === $to->id) {
            return;
        }
        $from = $lead->assignee?->name;
        $lead->update(['assigned_to' => $to->id]);
        $lead->log('assigned', 'Assigned to '.$to->name.($from ? " (was {$from})" : ''), $by, ['to' => $to->id]);
        Notify::send([$to], 'New lead for you', $lead->name.($lead->business ? " ({$lead->business})" : '').' · '.(Lead::CHANNELS[$lead->channel] ?? $lead->channel),
            route('crm.leads.show', $lead));
    }

    /** Active Sales Executive with the fewest open leads; none active: the Admin with the fewest */
    public static function pickAssignee(): ?User
    {
        $pool = User::where('role', Role::SalesExecutive)->where('is_active', true)->get()
            ->filter(fn (User $u) => $u->hasPermission(Permission::CrmAccess));
        if ($pool->isEmpty()) {
            $pool = self::admins();
        }
        $open = Lead::primary()->whereIn('status', Lead::OPEN)->whereIn('assigned_to', $pool->pluck('id'))
            ->selectRaw('assigned_to, count(*) as n')->groupBy('assigned_to')->pluck('n', 'assigned_to');

        return $pool->sortBy(fn (User $u) => [$open[$u->id] ?? 0, $u->id])->first();
    }

    /** People a lead can be given to: active Sales Executives (and others with the CRM permission) + Admins */
    public static function people(): Collection
    {
        return User::where('is_active', true)->where('role', '!=', Role::Client)->orderBy('name')->get()
            ->filter(fn (User $u) => $u->hasPermission(Permission::CrmAccess))->values();
    }

    private static function admins(): Collection
    {
        return User::where('role', Role::Admin)->where('is_active', true)->orderBy('id')->get();
    }
}
