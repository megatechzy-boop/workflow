<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One line of Settings > Problem log (made by App\Support\ProblemLog) */
class Problem extends Model
{
    public const KINDS = ['error' => 'App error', 'upload' => 'Upload failed', 'refused' => 'Form refused', 'background' => 'Background job'];

    public $timestamps = false;

    protected $fillable = ['kind', 'signature', 'fingerprint', 'title', 'detail', 'page', 'user_id', 'times', 'first_at', 'last_at', 'solved_at'];

    protected function casts(): array
    {
        return ['first_at' => 'datetime', 'last_at' => 'datetime', 'solved_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopeOpen(Builder $query): void
    {
        $query->whereNull('solved_at');
    }
}
