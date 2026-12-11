<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Daily tasks: the Admin gives a team member (SMM) work that repeats every day but Sunday; they tick it done per day */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('daily_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('client_id')->nullable()->constrained()->nullOnDelete();
            $table->string('title', 150);
            $table->string('details', 500)->nullable();
            $table->date('starts_on');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes(); // a deleted task keeps its past days
        });
        Schema::create('daily_task_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('daily_task_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->timestamp('done_at');
            $table->string('note', 300)->nullable();
            $table->unique(['daily_task_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_task_checks');
        Schema::dropIfExists('daily_tasks');
    }
};
