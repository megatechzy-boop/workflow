<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * WhatsApp inbox shows only business chats: a number saved in the phone's contacts (owner's personal contacts,
     * from the coexistence contacts sync) is hidden unless it is in the CRM (lead, Meta lead or client phone).
     * phone_key = last 10 digits, to match CRM numbers typed in any format.
     */
    public function up(): void
    {
        Schema::table('whatsapp_chats', function (Blueprint $table) {
            $table->boolean('is_phone_contact')->default(false)->after('name');
            $table->string('phone_key', 10)->nullable()->index()->after('wa_id');
        });

        // The number was linked on 2026-12-11: the contacts sync came first and made one named chat per saved contact
        // within a few seconds (before any history), so the named chats of those first minutes are the phone's contacts.
        $first = DB::table('whatsapp_chats')->min('created_at');
        $syncEnd = $first ? Carbon::parse($first)->addMinutes(2)->toDateTimeString() : null;
        DB::table('whatsapp_chats')->orderBy('id')->each(function ($chat) use ($syncEnd) {
            DB::table('whatsapp_chats')->where('id', $chat->id)->update([
                'phone_key' => substr($chat->wa_id, -10),
                'is_phone_contact' => (string) $chat->name !== '' && $chat->created_at <= $syncEnd,
            ]);
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_chats', function (Blueprint $table) {
            $table->dropIndex(['phone_key']);
            $table->dropColumn(['is_phone_contact', 'phone_key']);
        });
    }
};
