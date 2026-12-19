<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One ₹499 Instagram audit: made by the public /audit form, paid on Cashfree, PDF due 48 hours after the payment */
class AuditOrder extends Model
{
    public const BUSINESS_TYPES = ['Salon', 'Clinic', 'Restaurant / cafe', 'Shop', 'Classes', 'Real estate', 'Yoga', 'Fitness coach', 'Business coach', 'Other'];

    public const BUDGETS = ['Under ₹5,000', '₹5,000 - ₹10,000', '₹10,000 - ₹20,000', '₹20,000+'];

    public const TIMELINES = ['Right away', 'This month', 'In 1-3 months', 'I only want the audit'];

    /** utm_content of the running ads → a name for the team */
    public const ADS = ['1D' => 'Reel 1', '1E' => 'Reel 2 (AI)', '2E' => 'Carousel (AI)'];

    /** Filter on the Leads page */
    public const FILTERS = ['all' => 'All ₹499 audits', 'unpaid' => 'Not paid', 'to_send' => 'Paid, to send', 'sent' => 'Sent'];

    protected $fillable = ['lead_id', 'name', 'phone', 'instagram', 'business_type', 'ad', 'amount', 'gateway_ref', 'method',
        'paid_at', 'due_at', 'sent_at', 'refunded_at'];

    protected function casts(): array
    {
        return ['amount' => 'integer', 'paid_at' => 'datetime', 'due_at' => 'datetime', 'sent_at' => 'datetime', 'refunded_at' => 'datetime'];
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function scopeState(Builder $query, string $state): Builder
    {
        return match ($state) {
            'unpaid' => $query->whereNull('paid_at'),
            'to_send' => $query->whereNotNull('paid_at')->whereNull('sent_at')->whereNull('refunded_at'),
            'sent' => $query->whereNotNull('sent_at')->whereNull('refunded_at'),
            default => $query,
        };
    }

    public function toSend(): bool
    {
        return $this->paid_at && ! $this->sent_at && ! $this->refunded_at;
    }

    public function late(): bool
    {
        return $this->toSend() && $this->due_at->isPast();
    }

    public static function adName(?string $ad): string
    {
        return $ad ? (self::ADS[$ad] ?? "Ad {$ad}") : 'No ad';
    }

    /** @return array{string, string} text + badge colours */
    public function badge(): array
    {
        return match (true) {
            (bool) $this->refunded_at => ['Audit refunded', 'bg-gray-100 text-gray-700'],
            (bool) $this->sent_at => ['Audit sent', 'bg-green-100 text-green-800'],
            $this->late() => ['₹'.$this->amount.' paid · audit late', 'bg-red-100 text-red-700'],
            (bool) $this->paid_at => ['₹'.$this->amount.' paid · send by '.$this->due_at->format('d M, h:i a'), 'bg-green-100 text-green-800'],
            default => ['Audit not paid', 'bg-amber-100 text-amber-800'],
        };
    }
}
