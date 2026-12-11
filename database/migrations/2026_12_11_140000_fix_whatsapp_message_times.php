<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Messages that came by webhook (received, sent from the phone / Web, history) were saved in UTC, so they showed
 * 5½ hours early (2:15 pm as 8:45 am) and the free 24-hour window closed early. Move them to the app's time zone.
 */
return new class extends Migration
{
    public function up(): void
    {
        $shift = Carbon::now(config('app.timezone'))->utcOffset(); // minutes, 330 for India
        if ($shift === 0) {
            return;
        }
        DB::table('whatsapp_messages')->whereNotNull('sent_at')
            ->where(fn ($q) => $q->where('direction', 'in')->orWhere('source', 'phone'))
            ->orderBy('id')->each(function ($m) use ($shift) {
                DB::table('whatsapp_messages')->where('id', $m->id)->update(['sent_at' => Carbon::parse($m->sent_at)->addMinutes($shift)]);
            });
        // last_inbound_at only ever came from a webhook message; last_message_at = newest message
        DB::table('whatsapp_chats')->whereNotNull('last_inbound_at')->orderBy('id')->each(function ($c) use ($shift) {
            DB::table('whatsapp_chats')->where('id', $c->id)->update(['last_inbound_at' => Carbon::parse($c->last_inbound_at)->addMinutes($shift)]);
        });
        DB::table('whatsapp_chats')->whereExists(fn ($q) => $q->from('whatsapp_messages')->whereColumn('whatsapp_chat_id', 'whatsapp_chats.id'))
            ->orderBy('id')->each(function ($c) {
                DB::table('whatsapp_chats')->where('id', $c->id)
                    ->update(['last_message_at' => DB::table('whatsapp_messages')->where('whatsapp_chat_id', $c->id)->max('sent_at')]);
            });
    }

    public function down(): void {}
};
