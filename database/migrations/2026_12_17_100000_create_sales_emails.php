<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The shared sales@ mailbox (Sales > Email): mails read from its Inbox and mails the team sent from the app */
    public function up(): void
    {
        Schema::create('sales_emails', function (Blueprint $table) {
            $table->id();
            $table->string('direction', 3); // in | out
            $table->unsignedBigInteger('uid')->nullable()->unique(); // Inbox UID (incoming)
            $table->string('message_id', 255)->nullable()->index();
            $table->string('contact_email', 190)->index(); // the other side: one conversation per address
            $table->string('contact_name', 190)->nullable();
            $table->string('from_email', 190);
            $table->json('to');
            $table->json('cc')->nullable();
            $table->string('subject', 255)->nullable();
            $table->longText('body');
            $table->json('attachments')->nullable(); // [{name, path, size}]
            $table->foreignId('lead_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete(); // who sent it (out)
            $table->timestamp('read_at')->nullable();
            $table->timestamp('sent_at')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_emails');
    }
};
