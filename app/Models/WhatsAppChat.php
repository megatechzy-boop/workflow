<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** One customer number on the company WhatsApp; free replies only within 24 hours of their last message */
class WhatsAppChat extends Model
{
    protected $table = 'whatsapp_chats';

    protected $fillable = ['wa_id', 'name', 'is_phone_contact', 'last_message_at', 'last_inbound_at', 'unread', 'assigned_to', 'waiting_since'];

    protected function casts(): array
    {
        return ['last_message_at' => 'datetime', 'last_inbound_at' => 'datetime', 'is_phone_contact' => 'boolean', 'waiting_since' => 'datetime'];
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

    /**
     * Who the numbers are: chat id => client and / or lead with the same last 10 digits (a Sales Executive: only their own leads).
     *
     * @param  array<int, WhatsAppChat>  $chats
     * @return array<int, array{client?: Client, lead?: Lead}>
     */
    public static function people(array $chats, User $user): array
    {
        $keys = collect($chats)->pluck('phone_key', 'id')->filter();
        $sales = $user->isSalesExecutive();
        $clients = $sales ? collect() : Client::whereNotNull('phone')->get(['id', 'name', 'phone'])->keyBy(fn ($c) => (string) MetaLead::phoneKey($c->phone));
        $leads = Lead::whereIn('phone_key', $keys->values())->when($sales, fn ($q) => $q->visibleTo($user))->with('assignee:id,name')->get()->keyBy('phone_key');

        return $keys->map(fn ($key) => array_filter(['client' => $clients[$key] ?? null, 'lead' => $leads[$key] ?? null]))->filter()->all();
    }

    /** Is this number already known: any lead (also another person's) or a client */
    public static function isClientOrLead(self $chat): bool
    {
        return Lead::where('phone_key', $chat->phone_key)->orWhere('whatsapp_chat_id', $chat->id)->exists()
            || Client::whereNotNull('phone')->pluck('phone')->contains(fn ($p) => MetaLead::phoneKey($p) === $chat->phone_key);
    }

    /** The team member who handles this chat (null = everyone) */
    public function handler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    /** People this chat can be given to: those whose inbox shows it (a Sales Executive only for their own lead) */
    public function handlers(): \Illuminate\Support\Collection
    {
        return \App\Support\WhatsApp::team()->filter(fn (User $u) => ! $u->isSalesExecutive() || $this->isVisibleTo($u))->sortBy('name')->values();
    }

    /** "3 hours": how long the client waits for our reply; null = nothing to answer */
    public function waitingFor(): ?string
    {
        return $this->waiting_since?->diffForHumans(syntax: \Carbon\CarbonInterface::DIFF_ABSOLUTE);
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
