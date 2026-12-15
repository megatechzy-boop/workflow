<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** One customer number on the company WhatsApp; free replies only within 24 hours of their last message */
class WhatsAppChat extends Model
{
    protected $table = 'whatsapp_chats';

    protected $fillable = ['wa_id', 'name', 'is_phone_contact', 'last_message_at', 'last_inbound_at', 'unread'];

    protected function casts(): array
    {
        return ['last_message_at' => 'datetime', 'last_inbound_at' => 'datetime', 'is_phone_contact' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::saving(fn (WhatsAppChat $chat) => $chat->phone_key = substr((string) $chat->wa_id, -10));
    }

    /**
     * Business chats only: a number saved in the phone's contacts (the owner's personal contacts) stays hidden
     * unless it is in the CRM: a lead, a Meta lead or a client phone (last 10 digits).
     */
    public function scopeVisible(Builder $query): Builder
    {
        $clientKeys = Client::whereNotNull('phone')->pluck('phone')->map(fn ($p) => MetaLead::phoneKey($p))->filter()->unique()->values();

        return $query->where(fn ($q) => $q->where('is_phone_contact', false)
            ->orWhereIn('phone_key', Lead::whereNotNull('phone_key')->select('phone_key'))
            ->orWhereIn('phone_key', MetaLead::whereNotNull('phone_key')->select('phone_key'))
            ->when($clientKeys->isNotEmpty(), fn ($q) => $q->orWhereIn('phone_key', $clientKeys)));
    }

    public function isVisible(): bool
    {
        return ! $this->is_phone_contact || static::visible()->whereKey($this->id)->exists();
    }

    /** What a user's inbox shows: a Sales Executive only the chats of their own leads (Sales 1 never sees Sales 2's), everyone else all business chats */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if (! $user->isSalesExecutive()) {
            return $query->visible();
        }
        $own = Lead::visibleTo($user);

        return $query->where(fn ($q) => $q->whereIn('phone_key', (clone $own)->whereNotNull('phone_key')->select('phone_key'))
            ->orWhereIn('id', (clone $own)->whereNotNull('whatsapp_chat_id')->select('whatsapp_chat_id')));
    }

    public function isVisibleTo(User $user): bool
    {
        return static::visibleTo($user)->whereKey($this->id)->exists();
    }

    public function messages(): HasMany
    {
        return $this->hasMany(WhatsAppMessage::class, 'whatsapp_chat_id');
    }

    public function lastMessage(): HasOne
    {
        return $this->hasOne(WhatsAppMessage::class, 'whatsapp_chat_id')->latestOfMany('sent_at');
    }

    /** Until when a normal message can be sent (null = window closed, a template is needed) */
    public function windowEndsAt(): ?\Illuminate\Support\Carbon
    {
        $end = $this->last_inbound_at?->copy()->addDay();

        return $end && $end->isFuture() ? $end : null;
    }

    public function title(): string
    {
        return $this->name ?: '+'.$this->wa_id;
    }

    /** "98908 40101" / "+91 98908-40101" / "919890840101" => "919890840101" (10 digits get India's 91) */
    public static function normalise(string $number): string
    {
        $digits = preg_replace('/\D+/', '', $number);
        $digits = ltrim($digits, '0');

        return strlen($digits) === 10 ? '91'.$digits : $digits;
    }
}
