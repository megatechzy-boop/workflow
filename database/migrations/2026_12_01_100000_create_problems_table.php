<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('problems', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 20)->index();
            $table->char('signature', 40)->index(); // the same problem, whoever had it
            $table->char('fingerprint', 40)->unique(); // the same problem of the same person = one line
            $table->string('title');
            $table->text('detail')->nullable();
            $table->string('page', 300)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('times')->default(1);
            $table->timestamp('first_at')->nullable();
            $table->timestamp('last_at')->nullable()->index();
            $table->timestamp('solved_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('problems');
    }
};
