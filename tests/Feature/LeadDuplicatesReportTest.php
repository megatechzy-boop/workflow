<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Lead;
use App\Support\LeadDuplicates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** CRM step 2: the read-only duplicate leads report */
class LeadDuplicatesReportTest extends TestCase
{
    use RefreshDatabase;

    private function lead(string $name, string $phone, string $date, array $extra = []): Lead
    {
        $lead = Lead::create(['name' => $name, 'phone' => $phone, 'needs' => ['SEO'], 'goal' => 'More calls'] + $extra);
        $lead->forceFill(['created_at' => $date, 'updated_at' => $date])->saveQuietly();

        return $lead;
    }

    public function test_groups_by_last_10_digits_oldest_stays(): void
    {
        $first = $this->lead('Asha', '098765 43210', '2026-11-01');
        $second = $this->lead('Asha K', '+91 98765-43210', '2026-11-05');
        $third = $this->lead('Asha Kumar', '919876543210', '2026-11-20');
        $this->lead('Ravi', '9123456780', '2026-11-02');
        $this->lead('Short', '12345', '2026-11-03');

        $groups = LeadDuplicates::groups();
        $this->assertSame(['9876543210'], $groups->keys()->map(fn ($k) => (string) $k)->all()); // PHP keeps digit keys as int
        $this->assertSame([$first->id, $second->id, $third->id], $groups['9876543210']->pluck('id')->all());
        $this->assertSame('******3210', LeadDuplicates::mask('9876543210'));
        $this->assertSame('********3210', LeadDuplicates::mask('+91 98765-43210'));
    }

    public function test_report_masks_numbers_flags_and_writes_nothing(): void
    {
        $client = Client::create(['name' => 'Asha Studio']);
        $this->lead('Asha', '9876543210', '2026-11-01', ['status' => 'lost']);
        $won = $this->lead('Asha K', '+91 98765 43210', '2026-11-05', ['status' => 'won', 'client_id' => $client->id, 'remarks' => 'Signed']);
        $before = DB::table('leads')->orderBy('id')->get()->toJson();

        $code = Artisan::call('crm:duplicates-report');
        $out = Artisan::output();

        $this->assertSame(0, $code);
        $this->assertStringContainsString('leads that will be marked duplicate: 1', $out);
        $this->assertStringContainsString('deleted: 0', $out);
        $this->assertStringContainsString('******3210', $out);
        $this->assertStringContainsString("duplicate of #", $out);
        $this->assertStringContainsString('duplicate is Won, the kept lead is not', $out);
        $this->assertStringContainsString('duplicate is linked to a client', $out);
        $this->assertStringNotContainsString('9876543210', $out); // never a whole number
        $this->assertStringNotContainsString('98765', $out);
        $this->assertSame($before, DB::table('leads')->orderBy('id')->get()->toJson()); // nothing changed
        $this->assertSame('won', $won->fresh()->status);

        Lead::create(['name' => 'After', 'phone' => '9000000000', 'needs' => ['SEO'], 'goal' => 'x']); // writes work again afterwards
        $this->assertSame(3, Lead::count());
    }

    public function test_report_without_duplicates(): void
    {
        $this->lead('Ravi', '9123456780', '2026-11-02');

        Artisan::call('crm:duplicates-report');
        $this->assertStringContainsString('No duplicates', Artisan::output());
    }
}
