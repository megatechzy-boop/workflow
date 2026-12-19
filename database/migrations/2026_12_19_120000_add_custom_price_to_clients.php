<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** A client's own monthly price (null = the package's price) */
    public function up(): void
    {
        Schema::table('clients', fn (Blueprint $table) => $table->unsignedInteger('custom_price')->nullable());
    }

    public function down(): void
    {
        Schema::table('clients', fn (Blueprint $table) => $table->dropColumn('custom_price'));
    }
};
