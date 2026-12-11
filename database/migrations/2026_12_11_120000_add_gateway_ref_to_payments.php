<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Online payments (Razorpay): the gateway's payment id, so one payment is never saved twice */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->string('gateway_ref', 40)->nullable()->unique()->after('deposited_to');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropUnique(['gateway_ref']);
            $table->dropColumn('gateway_ref');
        });
    }
};
