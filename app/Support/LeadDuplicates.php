<?php

namespace App\Support;

use App\Models\MetaLead;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * CRM step 2: leads (website enquiries) that share a phone number (same last 10 digits).
 * The oldest lead of a group stays; the others will be marked duplicate_of_id = the oldest (never deleted).
 * Used by `crm:duplicates-report` (read-only) and later by the data migration, so the report shows exactly what it will do.
 */
class LeadDuplicates
{
    /**
     * @return Collection<string, Collection<int, object>> phone key => leads oldest first (first = the one that stays);
     *                                                      only keys with 2 or more leads
     */
    public static function groups(): Collection
    {
        return self::leads()->filter(fn ($l) => $l->phone_key !== null)->groupBy('phone_key')
            ->filter(fn (Collection $group) => $group->count() > 1);
    }

    /** All leads oldest first, each with its phone_key (null when the number has fewer than 10 digits) */
    public static function leads(): Collection
    {
        return DB::table('leads')->orderBy('created_at')->orderBy('id')
            ->get(['id', 'name', 'business', 'phone', 'status', 'client_id', 'remarks', 'created_at'])
            ->each(fn ($l) => $l->phone_key = MetaLead::phoneKey($l->phone));
    }

    /**
     * Fill phone_key on every lead. In a group the oldest keeps the number; the others get duplicate_of_id = the oldest
     * and no phone_key (UNIQUE), and the oldest gets a history line for each. Nothing is deleted.
     *
     * @return array{keys: int, duplicates: int}
     */
    public static function apply(): array
    {
        $keys = 0;
        $duplicates = 0;
        DB::transaction(function () use (&$keys, &$duplicates) {
            foreach (self::leads()->whereNotNull('phone_key')->groupBy('phone_key') as $group) {
                $keep = $group->first();
                DB::table('leads')->where('id', $keep->id)->update(['phone_key' => $keep->phone_key]);
                $keys++;
                foreach ($group->slice(1) as $lead) {
                    DB::table('leads')->where('id', $lead->id)->update(['phone_key' => null, 'duplicate_of_id' => $keep->id]);
                    DB::table('lead_activities')->insert([
                        'lead_id' => $keep->id, 'type' => 'duplicate', 'created_at' => now(),
                        'body' => "Same number enquired again: lead #{$lead->id} ({$lead->name}), status {$lead->status}".($lead->remarks ? ". Remarks: {$lead->remarks}" : ''),
                        'meta' => json_encode(['lead_id' => $lead->id, 'status' => $lead->status, 'client_id' => $lead->client_id, 'at' => $lead->created_at]),
                    ]);
                    $duplicates++;
                }
            }
        });

        return ['keys' => $keys, 'duplicates' => $duplicates];
    }

    /** "9876543210" => "******3210" (reports never show a whole number) */
    public static function mask(?string $phone): string
    {
        $digits = preg_replace('/\D/', '', (string) $phone);

        return $digits === '' ? '-' : str_repeat('*', max(strlen($digits) - 4, 2)).substr($digits, -4);
    }

    /** Things the owner should look at before the merge (the newer lead is the "better" one) */
    public static function warnings(object $keep, object $duplicate): array
    {
        $notes = [];
        if ($duplicate->status === 'won' && $keep->status !== 'won') {
            $notes[] = 'duplicate is Won, the kept lead is not';
        }
        if ($duplicate->client_id && ! $keep->client_id) {
            $notes[] = 'duplicate is linked to a client';
        }
        if ($keep->client_id && $duplicate->client_id && $keep->client_id !== $duplicate->client_id) {
            $notes[] = 'linked to a different client';
        }
        if (filled($duplicate->remarks)) {
            $notes[] = 'has remarks (copied to history)';
        }

        return $notes;
    }
}
