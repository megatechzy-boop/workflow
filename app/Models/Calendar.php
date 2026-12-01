<?php

namespace App\Models;

use App\Enums\CalendarStatus;
use App\Enums\PostType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Calendar extends Model
{
    protected $fillable = ['client_id', 'month', 'status', 'created_by'];

    protected $attributes = ['status' => 'draft'];

    protected function casts(): array
    {
        return ['month' => 'date', 'status' => CalendarStatus::class];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function items(): HasMany
    {
        // Rows without a date (drafts) come last
        return $this->hasMany(CalendarItem::class)->orderByRaw('post_date is null')->orderBy('post_date')->orderBy('id');
    }

    /** Rows per format, for the package counter: ['post' => 4, 'carousel' => 2, 'reel' => 5] */
    public function formatCounts(): array
    {
        $counts = array_fill_keys(array_map(fn (PostType $t) => $t->value, PostType::cases()), 0);
        foreach ($this->items as $item) {
            foreach ($item->formats() as $format) {
                $counts[$format->value]++;
            }
        }

        return $counts;
    }

    /** The Customer approved some rows, the others are still open (quick posts never waited for the Customer) */
    public function isPartlyApproved(): bool
    {
        $rows = $this->items->where('is_quick', false);

        return $this->status !== CalendarStatus::ClientApproved && $rows->contains('client_status', 'approved')
            && $rows->contains(fn ($i) => $i->client_status !== 'approved');
    }

    /** "Partially approved · Reel pending, Post revision"; else the plain status */
    public function statusLabel(): string
    {
        if (! $this->isPartlyApproved()) {
            return $this->status->label();
        }
        $open = $this->items->where('is_quick', false)->where('client_status', '!=', 'approved');
        $parts = [];
        foreach (['' => 'pending', 'revision' => 'revision', 'later' => 'video later'] as $value => $word) {
            $rows = $open->filter(fn ($i) => (string) $i->client_status === $value);
            foreach (PostType::cases() as $type) {
                if ($rows->contains(fn ($i) => in_array($type, $i->formats(), true))) {
                    $parts[] = $type->label().' '.$word;
                }
            }
        }

        return ($this->status === CalendarStatus::ApproverApproved ? 'Partially approved' : $this->status->label().' · partially approved')
            .' · '.implode(', ', $parts);
    }

    public function statusColor(): string
    {
        return $this->status === CalendarStatus::ApproverApproved && $this->isPartlyApproved() ? 'bg-purple-100 text-purple-800' : $this->status->color();
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(CalendarReview::class)->latest('id');
    }
}
