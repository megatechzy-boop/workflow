<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One mail of the shared sales@ mailbox (App\Support\SalesEmails): one conversation per contact_email */
class SalesEmail extends Model
{
    protected $fillable = ['direction', 'uid', 'message_id', 'contact_email', 'contact_name', 'from_email', 'to', 'cc', 'subject', 'body',
        'attachments', 'lead_id', 'user_id', 'read_at', 'sent_at'];

    protected function casts(): array
    {
        return ['to' => 'array', 'cc' => 'array', 'attachments' => 'array', 'read_at' => 'datetime', 'sent_at' => 'datetime'];
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Incoming mails nobody has opened yet (the inbox is shared, so one read state for the team) */
    public static function unreadCount(): int
    {
        return self::where('direction', 'in')->whereNull('read_at')->count();
    }
}
