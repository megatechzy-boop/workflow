<?php

namespace App\Models;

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

    public const STATUSES = ['new' => 'New', 'contacted' => 'Contacted', 'won' => 'Won', 'lost' => 'Lost'];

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

    /** "098765 43210" / "+91 98765-43210" => "919876543210" (for tel: and wa.me) */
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
