<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A planned call / WhatsApp / meeting / email for a lead; done_at is set when it is done */
class LeadFollowUp extends Model
{
    public const TYPES = ['call' => 'Call', 'whatsapp' => 'WhatsApp', 'meeting' => 'Meeting', 'email' => 'Email'];

    protected $fillable = ['lead_id', 'assigned_to', 'created_by', 'due_at', 'type', 'note', 'done_at', 'outcome'];

    protected function casts(): array
    {
        return ['due_at' => 'datetime', 'done_at' => 'datetime'];
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }
}
