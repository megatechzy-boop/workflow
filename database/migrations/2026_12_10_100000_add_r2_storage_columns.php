<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Where the file is: 'local' (this server) or 'r2' (Cloudflare R2)
        Schema::table('assets', function (Blueprint $table) {
            $table->string('disk', 10)->default('local')->after('path');
            $table->boolean('pinned')->default(false)->after('disk'); // brand file kept for good, on this server
            $table->timestamp('delete_after')->nullable()->after('pinned');
            $table->timestamp('delete_notice_at')->nullable()->after('delete_after');
        });
        Schema::table('content_media', function (Blueprint $table) {
            $table->string('disk', 10)->default('local')->after('path');
        });
        Schema::table('contents', function (Blueprint $table) {
            $table->timestamp('published_at')->nullable()->after('status');
        });

        // Files already there get the full 60 days from today, so nothing goes before the team pins what it keeps
        DB::table('assets')->update(['delete_after' => now()->addDays(60)]);
        DB::table('contents')->where('status', 'published')->update(['published_at' => DB::raw('updated_at')]);
    }

    public function down(): void
    {
        Schema::table('assets', function (Blueprint $table) {
            $table->dropColumn(['disk', 'pinned', 'delete_after', 'delete_notice_at']);
        });
        Schema::table('content_media', function (Blueprint $table) {
            $table->dropColumn('disk');
        });
        Schema::table('contents', function (Blueprint $table) {
            $table->dropColumn('published_at');
        });
    }
};
