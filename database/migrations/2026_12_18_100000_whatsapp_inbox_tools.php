<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** WhatsApp inbox: quick replies, who handles a chat, and since when a client waits for our reply */
    public function up(): void
    {
        Schema::create('whatsapp_replies', function (Blueprint $table) {
            $table->id();
            $table->string('title', 60);
            $table->string('body', 1000);
            $table->timestamps();
        });

        Schema::table('whatsapp_chats', function (Blueprint $table) {
            $table->foreignId('assigned_to')->nullable()->after('unread')->constrained('users')->nullOnDelete();
            $table->dateTime('waiting_since')->nullable()->index()->after('unread');
        });

        // Chats of the last 7 days whose last word is the client's: waiting since their first message after our last one
        DB::table('whatsapp_chats')->where('last_message_at', '>', now()->subDays(7))->orderBy('id')->each(function ($chat) {
            $messages = fn (string $direction) => DB::table('whatsapp_messages')->where('whatsapp_chat_id', $chat->id)->where('direction', $direction);
            $lastOut = $messages('out')->max('sent_at');
            $since = $messages('in')->where('type', '!=', 'other')->when($lastOut, fn ($q) => $q->where('sent_at', '>', $lastOut))->min('sent_at');
            if ($since) {
                DB::table('whatsapp_chats')->where('id', $chat->id)->update(['waiting_since' => $since]);
            }
        });

        // A few to start with; the Admin edits them in Settings > WhatsApp > Quick replies
        $address = str_replace("\n", ', ', (string) config('business.address'));
        DB::table('whatsapp_replies')->insert(array_map(fn ($r) => ['title' => $r[0], 'body' => $r[1], 'created_at' => now(), 'updated_at' => now()], [
            ['Thank you', 'Hi {name}, thank you for your message. We will check and get back to you shortly.'],
            ['Payment received', 'Hi {name}, thank you! We have received your payment.'],
            ['Package details', "Hi {name}, please tell us your business name, your city and what you need (posts, reels, ads or website). We will send you the right package."],
            ['Office address', "Our office: {$address}"],
        ]));
    }

    public function down(): void
    {
        Schema::table('whatsapp_chats', function (Blueprint $table) {
            $table->dropConstrainedForeignId('assigned_to');
            $table->dropIndex(['waiting_since']);
            $table->dropColumn('waiting_since');
        });
        Schema::dropIfExists('whatsapp_replies');
    }
};
