<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The ₹499 Instagram audit sold on www.megatechzy.com/audit: form (a CRM lead) → Cashfree → audit within 48 hours */
    public function up(): void
    {
        Schema::create('audit_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lead_id')->nullable()->constrained()->nullOnDelete(); // always the first lead of the number
            $table->string('name', 100);
            $table->string('phone', 10)->index(); // last 10 digits
            $table->string('instagram', 30);
            $table->string('business_type', 40);
            $table->string('ad', 30)->nullable(); // utm_content of the ad
            $table->unsignedInteger('amount');
            $table->string('gateway_ref', 60)->nullable()->unique();
            $table->string('method', 60)->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('due_at')->nullable();
            $table->timestamp('sent_at')->nullable(); // the PDF went to the buyer
            $table->timestamp('refunded_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_orders');
    }
};
