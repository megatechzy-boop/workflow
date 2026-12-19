<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A sales lead of Mega Techzy (CRM). Website enquiries since the start; manual, Excel, Meta ads and WhatsApp later.
 * One lead per phone number: phone_key (last 10 digits) is UNIQUE; the same number again is saved as a duplicate of
 * the first lead (duplicate_of_id, no phone_key) and noted in that lead's history. Nothing is deleted.
 */
class Lead extends Model
{
    public const NEEDS = ['Social Media Marketing', 'SEO', 'Google / Meta Ads', 'Website Development', 'Software / App Development',
        'Branding & Creative', 'AI & Automation', 'Not sure yet'];

    public const BUDGETS = ['Under ₹5,000', '₹5,000 - ₹10,000 (Starter/Growth)', '₹10,000 - ₹20,000 (Growth/Scale)',
        '₹20,000 - ₹50,000 (Scale/Premium)', '₹50,000+', 'Not sure - please suggest'];

    public const TIMELINES = ['Immediately', 'Within 2 weeks', 'Within a month', 'Just exploring'];

    /** Pipeline stages, in order */
    public const STATUSES = ['new' => 'New', 'contacted' => 'Contacted', 'interested' => 'Interested', 'proposal' => 'Proposal',
        'negotiation' => 'Negotiation', 'won' => 'Won', 'lost' => 'Lost'];

    /** Badge colours per stage */
    public const STAGE_BADGES = ['new' => 'bg-accent-50 text-accent-600', 'contacted' => 'bg-sky-100 text-sky-800', 'interested' => 'bg-blue-100 text-blue-800',
        'proposal' => 'bg-purple-100 text-purple-800', 'negotiation' => 'bg-amber-100 text-amber-800', 'won' => 'bg-green-100 text-green-800', 'lost' => 'bg-red-100 text-red-700'];

    /** Stages still being worked on */
    public const OPEN = ['new', 'contacted', 'interested', 'proposal', 'negotiation'];

    public const CHANNELS = ['manual' => 'Added by hand', 'excel' => 'Excel', 'website' => 'Website', 'meta_ads' => 'Meta ads', 'whatsapp' => 'WhatsApp'];

    /** Quick notes on the lead page */
    public const QUICK_NOTES = ['Called, no answer', 'Called, will call back', 'Interested, sending details', 'Price sent', 'Not interested'];

    /** The privacy notice a person agrees to on /enquiry (DPDP); its version is saved in the lead's history */
    public const PRIVACY_URL = 'https://www.megatechzy.com/privacy-policy';

    public const PRIVACY_VERSION = '2026-12-10';

    /** DPDP: leads are deleted this many years after the person last enquired, unless they became a client */
    public const KEEP_YEARS = 2;

    protected $fillable = ['name', 'business', 'phone', 'alt_phone', 'email', 'city', 'needs', 'goal', 'budget', 'timeline', 'source', 'notes',
        'channel', 'source_detail', 'status', 'expected_value', 'lost_reason', 'remarks', 'client_id', 'assigned_to', 'created_by',
        'next_follow_up_at', 'last_activity_at', 'won_at', 'lost_at', 'meta_lead_id', 'whatsapp_chat_id'];

    protected $attributes = ['status' => 'new', 'channel' => 'website'];

    protected function casts(): array
    {
        return ['needs' => 'array', 'expected_value' => 'decimal:2', 'next_follow_up_at' => 'datetime', 'last_activity_at' => 'datetime',
            'won_at' => 'datetime', 'lost_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        // Duplicate check on phone: the first lead with a number keeps it, a later one points to it
        static::saving(function (Lead $lead) {
            if ($lead->exists && ! $lead->isDirty('phone')) {
                return;
            }
            $key = MetaLead::phoneKey($lead->phone);
            $first = $key ? static::where('phone_key', $key)->when($lead->exists, fn ($q) => $q->whereKeyNot($lead->id))->value('id') : null;
            $lead->phone_key = $first ? null : $key;
            $lead->duplicate_of_id = $first;
        });
        static::created(function (Lead $lead) {
            if ($lead->duplicate_of_id) {
                LeadActivity::create(['lead_id' => $lead->duplicate_of_id, 'type' => 'duplicate',
                    'body' => "Same number enquired again: lead #{$lead->id} ({$lead->name}) via {$lead->channel}",
                    'meta' => ['lead_id' => $lead->id, 'channel' => $lead->channel]]);
            }
        });
    }

    public function duplicateOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'duplicate_of_id');
    }

    public function duplicates(): HasMany
    {
        return $this->hasMany(self::class, 'duplicate_of_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    /** Newest first */
    public function activities(): HasMany
    {
        return $this->hasMany(LeadActivity::class)->latest('created_at')->latest('id');
    }

    public function followUps(): HasMany
    {
        return $this->hasMany(LeadFollowUp::class)->orderBy('due_at');
    }

    /** ₹499 Instagram audits of this number, newest first */
    public function audits(): HasMany
    {
        return $this->hasMany(AuditOrder::class)->latest('id');
    }

    /** Leads a user may open: Admin all; anyone else the leads assigned to them (or added by them and not assigned yet) */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $user->isAdmin() ? $query : $query->where(fn ($q) => $q->where('assigned_to', $user->id)
            ->orWhere(fn ($w) => $w->whereNull('assigned_to')->where('created_by', $user->id)));
    }

    /** Without the repeat enquiries (they are shown on the first lead) */
    public function scopePrimary(Builder $query): Builder
    {
        return $query->whereNull('duplicate_of_id');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    /** Add a line to the history and mark the lead as worked on */
    public function log(string $type, ?string $body = null, ?User $user = null, array $meta = []): LeadActivity
    {
        $activity = $this->activities()->create(['user_id' => $user?->id, 'type' => $type, 'body' => $body, 'meta' => $meta ?: null]);
        $this->forceFill(['last_activity_at' => now()])->saveQuietly();

        return $activity;
    }

    /** Earliest open follow-up, kept on the lead for lists and filters */
    public function refreshNextFollowUp(): void
    {
        $this->forceFill(['next_follow_up_at' => $this->followUps()->whereNull('done_at')->min('due_at')])->saveQuietly();
    }

    /** "098765 43210" / "+91 98765-43210" => "919876543210" (for tel: and wa.me) */
    /** People with the WhatsApp inbox open the lead's chat in the app; others their own WhatsApp */
    public function opensInbox(): bool
    {
        return \App\Support\WhatsApp::ready() && (bool) auth()->user()?->hasPermission(\App\Enums\Permission::WhatsAppChat);
    }

    public function whatsappUrl(): string
    {
        return $this->opensInbox() ? route('whatsapp.lead', $this) : 'https://wa.me/'.$this->phoneDigits();
    }

    public function phoneDigits(): string
    {
        $digits = ltrim(preg_replace('/\D/', '', $this->phone), '0');

        return strlen($digits) === 10 ? '91'.$digits : $digits;
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }
}
