<?php

namespace App\Models;

use App\Enums\ContentStatus;
use App\Enums\PostType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Content extends Model
{
    protected $fillable = ['post_type', 'approver_id', 'status', 'current_version', 'minor_fix'];

    protected function casts(): array
    {
        return ['status' => ContentStatus::class, 'minor_fix' => 'boolean', 'published_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        // When it went live: its old versions' files go 7 days later, its final files move to R2 (storage:cleanup / storage:offload)
        static::saving(function (Content $content) {
            if ($content->isDirty('status') && $content->status === ContentStatus::Published && ! $content->published_at) {
                $content->published_at = now();
            }
        });
        // Live: the client gets the link on WhatsApp
        static::saved(function (Content $content) {
            if ($content->wasChanged('status') && $content->status === ContentStatus::Published) {
                \App\Support\ClientWhatsApp::published($content);
            }
        });
    }

    /** "carousel" (new: one upload for all platforms) or legacy "linkedin_carousel" => PostType::Carousel */
    public function type(): PostType
    {
        return self::typeOf($this->post_type);
    }

    public static function typeOf(string $postType): PostType
    {
        return PostType::from(str_contains($postType, '_') ? substr(strrchr($postType, '_'), 1) : $postType);
    }

    /** "Carousel · Instagram, LinkedIn" (legacy rows keep "LinkedIn Carousel") */
    public function typeLabel(): string
    {
        if (str_contains($this->post_type, '_')) {
            return CalendarItem::typeOptions()[$this->post_type] ?? $this->post_type;
        }

        return $this->task->item->formatLabel($this->type());
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    /** Posts this user reviews: the ones they are approver of, and every post of their brands (brand SMM) */
    public function scopeReviewableBy($query, User $user)
    {
        $brands = $user->reviewBrandIds();

        return $query->where(fn ($q) => $q->where('approver_id', $user->id)
            ->when($brands, fn ($q) => $q->orWhereHas('task.item.calendar', fn ($c) => $c->whereIn('client_id', $brands))));
    }

    /** The approver, Admin, or an SMM of the post's brand */
    public function reviewableBy(User $user): bool
    {
        return $this->approver_id === $user->id || $user->isAdmin()
            || in_array($this->task->item->calendar->client_id, $user->reviewBrandIds(), true);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approver_id');
    }

    public function versions(): HasMany
    {
        return $this->hasMany(ContentVersion::class)->orderBy('number');
    }

    /** Facebook / Instagram posts of this content (one per platform) */
    public function metaPosts(): HasMany
    {
        return $this->hasMany(MetaPost::class);
    }

    /** Rule: no scheduling or publishing without a caption on the current version */
    public function hasCaption(): bool
    {
        return trim((string) $this->versions()->where('number', $this->current_version)->value('caption')) !== '';
    }

    public function comments(): HasMany
    {
        return $this->hasMany(ContentComment::class)->orderBy('id');
    }
}
