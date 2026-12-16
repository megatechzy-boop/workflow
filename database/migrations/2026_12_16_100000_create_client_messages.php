<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** WhatsApp messages the app sends to clients by itself (ClientWhatsApp): one row per message, sent by whatsapp:clients */
    public function up(): void
    {
        Schema::create('client_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 20);
            $table->string('key', 80)->unique(); // one message per thing (bill, payment, post, day…)
            $table->json('data')->nullable();
            $table->string('status', 10)->default('waiting'); // waiting | sent | skipped | failed
            $table->string('note', 255)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_messages');
    }
};
