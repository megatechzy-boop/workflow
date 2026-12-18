<?php

namespace App\Support;

use App\Models\WhatsAppChat;
use App\Models\WhatsAppMenu;
use App\Models\WhatsAppMessage;
use Throwable;

/**
 * Auto menu of the company WhatsApp (Settings > WhatsApp > Auto menu). Only a really new number gets it, once: its first
 * message ever, not a client, not a lead, not saved in the phone. The chat stays unread and in "Needs reply" for the team.
 */
class WhatsAppAutoMenu
{
    /** @param  array  $m  the message as Meta sent it */
    public static function answer(WhatsAppChat $chat, WhatsAppMessage $message, array $m): void
    {
        $menu = WhatsAppMenu::current();
        if (! $menu->enabled || $message->sent_at->lt(now()->subMinutes(10))) { // an old message that Meta delivered late
            return;
        }
        try {
            $tapped = $m['interactive']['button_reply']['id'] ?? null;
            if ($tapped !== null) {
                $answer = preg_match('/^menu-(\d)$/', (string) $tapped, $n) ? ($menu->buttons[(int) $n[1]]['answer'] ?? null) : null;
                $answer && WhatsApp::sendText($chat, self::fill($answer, $chat), null);
            } elseif (($m['type'] ?? '') !== 'reaction' && self::isNew($chat)) {
                WhatsApp::sendButtons($chat, self::fill($menu->greeting, $chat), array_column($menu->buttons, 'title'));
            }
        } catch (Throwable $e) {
            report($e); // the message itself is saved and the team was told
        }
    }

    private static function isNew(WhatsAppChat $chat): bool
    {
        return ! $chat->is_phone_contact && $chat->messages()->count() === 1
            && ! WhatsAppChat::isClientOrLead($chat);
    }

    private static function fill(string $text, WhatsAppChat $chat): string
    {
        return str_replace('{name}', WhatsAppSend::firstName((string) $chat->name), $text);
    }
}
