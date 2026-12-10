<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // Owner's rule: only Customer uploads go to R2 and are deleted after 60 days; team uploads (logo, brand kit, library) are kept
    public function up(): void
    {
        $team = DB::table('users')->where('role', '!=', 'client')->pluck('id');
        DB::table('assets')->whereIn('uploaded_by', $team)->update(['delete_after' => null, 'delete_notice_at' => null, 'pinned' => false]);
    }

    public function down(): void
    {
        // nothing to undo: the dates came from the previous migration
    }
};
