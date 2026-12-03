<?php

use App\Support\LeadDuplicates;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * CRM step 2 (B): phone_key for existing leads. Same number twice: the oldest keeps it, the others are marked
     * duplicate_of_id (never deleted). `php artisan crm:duplicates-report` shows beforehand what this does.
     */
    public function up(): void
    {
        LeadDuplicates::apply();
    }

    public function down(): void
    {
        DB::table('lead_activities')->where('type', 'duplicate')->delete();
        DB::table('leads')->update(['phone_key' => null, 'duplicate_of_id' => null]);
    }
};
