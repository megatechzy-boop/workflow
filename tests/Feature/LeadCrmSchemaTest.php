<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadFollowUp;
use App\Models\User;
use App\Support\LeadDuplicates;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** CRM step 2: CRM columns on leads, one lead per phone number, follow-ups and history */
class LeadCrmSchemaTest extends TestCase
{
    use RefreshDatabase;

    private function enquiry(string $phone, string $name = 'Asha'): array
    {
        return ['name' => $name, 'phone' => $phone, 'needs' => ['SEO'], 'goal' => 'More calls', 'consent' => '1'];
    }

    public function test_same_number_from_the_website_form_is_saved_as_a_duplicate(): void
    {
        $this->post(route('enquiry.submit'), $this->enquiry('098765 43210'))->assertRedirect(route('enquiry.thanks'));
        $this->post(route('enquiry.submit'), $this->enquiry('+91 98765-43210', 'Asha K'))->assertRedirect(route('enquiry.thanks'));

        [$first, $again] = Lead::orderBy('id')->get()->all();
        $this->assertSame('9876543210', $first->phone_key);
        $this->assertNull($first->duplicate_of_id);
        $this->assertNull($again->phone_key);
        $this->assertSame($first->id, $again->duplicate_of_id);
        $this->assertSame('website', $again->channel);
        $this->assertSame(2, Lead::count()); // nothing deleted
        $this->assertSame(1, $first->activities()->where('type', 'duplicate')->count());
        $this->assertSame([$again->id], $first->duplicates()->pluck('id')->all());
    }

    public function test_phone_key_is_unique_in_the_database(): void
    {
        Lead::create(['name' => 'A', 'phone' => '9876543210', 'channel' => 'manual']);

        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('leads')->insert(['name' => 'B', 'phone' => '9876543210', 'phone_key' => '9876543210', 'status' => 'new', 'channel' => 'manual']);
    }

    public function test_manual_lead_without_needs_or_goal_and_short_numbers(): void
    {
        $lead = Lead::create(['name' => 'Walk-in', 'phone' => '12345', 'channel' => 'manual']);
        $other = Lead::create(['name' => 'Walk-in 2', 'phone' => '12345', 'channel' => 'manual']);

        $this->assertNull($lead->fresh()->needs);
        $this->assertNull($lead->fresh()->phone_key); // too short to check
        $this->assertNull($other->fresh()->duplicate_of_id);
    }

    public function test_changing_the_phone_checks_again(): void
    {
        $first = Lead::create(['name' => 'A', 'phone' => '9876543210', 'channel' => 'manual']);
        $second = Lead::create(['name' => 'B', 'phone' => '9123456780', 'channel' => 'manual']);

        $second->update(['phone' => '+91 98765 43210']);
        $this->assertSame([null, $first->id], [$second->fresh()->phone_key, $second->fresh()->duplicate_of_id]);
        $second->update(['phone' => '9000000001']);
        $this->assertSame(['9000000001', null], [$second->fresh()->phone_key, $second->fresh()->duplicate_of_id]);
        $first->update(['name' => 'A2']); // no phone change: key stays
        $this->assertSame('9876543210', $first->fresh()->phone_key);
    }

    public function test_migration_fill_marks_older_leads_without_deleting(): void
    {
        $rows = [['Old', '098765 43210', 'lost', '2026-11-01'], ['New', '+91 98765 43210', 'won', '2026-11-05'], ['Ravi', '9123456780', 'new', '2026-11-02']];
        foreach ($rows as [$name, $phone, $status, $at]) {
            DB::table('leads')->insert(['name' => $name, 'phone' => $phone, 'status' => $status, 'channel' => 'website', 'created_at' => $at, 'updated_at' => $at]);
        }

        $this->assertSame(['keys' => 2, 'duplicates' => 1], LeadDuplicates::apply());

        $old = Lead::where('name', 'Old')->sole();
        $new = Lead::where('name', 'New')->sole();
        $this->assertSame(['9876543210', null], [$old->phone_key, $old->duplicate_of_id]);
        $this->assertSame([null, $old->id, 'won'], [$new->phone_key, $new->duplicate_of_id, $new->status]);
        $this->assertSame('9123456780', Lead::where('name', 'Ravi')->value('phone_key'));
        $this->assertSame(3, Lead::count());
        $this->assertStringContainsString('lead #'.$new->id, $old->activities()->sole()->body);
    }

    public function test_follow_ups_and_history_belong_to_the_lead(): void
    {
        $user = User::factory()->create();
        $lead = Lead::create(['name' => 'A', 'phone' => '9876543210', 'channel' => 'manual', 'assigned_to' => $user->id]);
        LeadFollowUp::create(['lead_id' => $lead->id, 'assigned_to' => $user->id, 'due_at' => '2026-12-05 11:00', 'type' => 'call']);
        LeadActivity::create(['lead_id' => $lead->id, 'user_id' => $user->id, 'type' => 'note', 'body' => 'Called', 'meta' => ['x' => 1]]);

        $this->assertSame($user->id, $lead->assignee->id);
        $this->assertSame('2026-12-05 11:00', $lead->followUps()->sole()->due_at->format('Y-m-d H:i'));
        $this->assertSame(['x' => 1], $lead->activities()->sole()->meta);

        $lead->delete(); // their rows go with the lead
        $this->assertSame([0, 0], [LeadFollowUp::count(), LeadActivity::count()]);
    }
}
