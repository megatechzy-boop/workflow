<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * CRM step 2 (A): the existing `leads` table becomes the CRM lead (nothing dropped), plus follow-ups and history.
     * phone_key = last 10 digits, UNIQUE: one lead per number; a repeat gets duplicate_of_id and no phone_key.
     */
    public function up(): void
    {
        // Manual / Excel / WhatsApp leads may have no "needs" or "goal" (the website form still asks for both)
        Schema::table('leads', function (Blueprint $table) {
            $table->json('needs')->nullable()->change();
            $table->text('goal')->nullable()->change();
        });

        Schema::table('leads', function (Blueprint $table) {
            $table->string('phone_key', 10)->nullable()->unique()->after('phone');
            $table->foreignId('duplicate_of_id')->nullable()->after('phone_key')->constrained('leads')->nullOnDelete();
            $table->string('alt_phone', 30)->nullable()->after('duplicate_of_id');
            $table->string('city', 100)->nullable()->after('email');
            // How the lead reached us: manual | excel | website | meta_ads | whatsapp ("source" stays the form's "How did you hear about us?")
            $table->string('channel', 20)->default('website')->index()->after('source');
            $table->string('source_detail')->nullable()->after('channel'); // form / campaign / sheet name
            $table->decimal('expected_value', 12, 2)->nullable()->after('status');
            $table->string('lost_reason')->nullable()->after('expected_value');
            $table->foreignId('assigned_to')->nullable()->after('lost_reason')->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->after('assigned_to')->constrained('users')->nullOnDelete();
            $table->dateTime('next_follow_up_at')->nullable()->after('created_by');
            $table->dateTime('last_activity_at')->nullable()->after('next_follow_up_at');
            $table->dateTime('won_at')->nullable()->after('last_activity_at');
            $table->dateTime('lost_at')->nullable()->after('won_at');
            $table->foreignId('meta_lead_id')->nullable()->after('client_id')->constrained('meta_leads')->nullOnDelete();
            $table->foreignId('whatsapp_chat_id')->nullable()->after('meta_lead_id')->constrained('whatsapp_chats')->nullOnDelete();
            $table->index(['assigned_to', 'status']);
            $table->index(['status', 'next_follow_up_at']);
        });

        Schema::create('lead_follow_ups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('due_at')->index();
            $table->string('type', 12)->default('call'); // call | whatsapp | meeting | email
            $table->text('note')->nullable();
            $table->dateTime('done_at')->nullable();
            $table->string('outcome')->nullable();
            $table->timestamps();
            $table->index(['assigned_to', 'done_at', 'due_at']);
        });

        // History: only added to, never edited
        Schema::create('lead_activities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete(); // null = the system
            $table->string('type', 20)->index();
            $table->text('body')->nullable();
            $table->json('meta')->nullable();
            $table->timestamp('created_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_activities');
        Schema::dropIfExists('lead_follow_ups');

        // Foreign keys first: MariaDB uses the (assigned_to, status) index for the assigned_to key
        Schema::table('leads', function (Blueprint $table) {
            foreach (['duplicate_of_id', 'assigned_to', 'created_by', 'meta_lead_id', 'whatsapp_chat_id'] as $fk) {
                $table->dropForeign([$fk]);
            }
        });
        Schema::table('leads', function (Blueprint $table) {
            $table->dropIndex(['assigned_to', 'status']);
            $table->dropIndex(['status', 'next_follow_up_at']);
            $table->dropUnique(['phone_key']);
            $table->dropIndex(['channel']);
            $table->dropColumn(['phone_key', 'duplicate_of_id', 'alt_phone', 'city', 'channel', 'source_detail', 'expected_value',
                'lost_reason', 'assigned_to', 'created_by', 'next_follow_up_at', 'last_activity_at', 'won_at', 'lost_at',
                'meta_lead_id', 'whatsapp_chat_id']);
        });

        // Back to NOT NULL: empty values get a placeholder first so no row is lost
        DB::table('leads')->whereNull('needs')->update(['needs' => '[]']);
        DB::table('leads')->whereNull('goal')->update(['goal' => '']);
        Schema::table('leads', function (Blueprint $table) {
            $table->json('needs')->nullable(false)->change();
            $table->text('goal')->nullable(false)->change();
        });
    }
};
