<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One daily task ticked done on one day (+ an optional note or link) */
class DailyTaskCheck extends Model
{
    public $timestamps = false;

    protected $fillable = ['daily_task_id', 'date', 'done_at', 'note'];

    protected function casts(): array
    {
        return ['date' => 'date', 'done_at' => 'datetime'];
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(DailyTask::class, 'daily_task_id')->withTrashed();
    }
}
