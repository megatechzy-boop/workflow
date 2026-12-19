<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The Video Editor asks the Customer to shoot a Reel's video again (Reshoot); the task waits meanwhile */
    public function up(): void
    {
        Schema::create('reshoots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('calendar_item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('requested_by')->constrained('users')->cascadeOnDelete();
            $table->string('reason', 20);
            $table->string('note', 500);
            $table->json('old_asset_ids'); // the files that were there when it was asked
            $table->timestamp('done_at')->nullable(); // the new video came
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
        });
        Schema::table('tasks', fn (Blueprint $table) => $table->timestamp('waiting_since')->nullable()); // waiting for the Customer's new video
    }

    public function down(): void
    {
        Schema::table('tasks', fn (Blueprint $table) => $table->dropColumn('waiting_since'));
        Schema::dropIfExists('reshoots');
    }
};
