<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One WhatsApp message the app sends to a client by itself (App\Support\ClientWhatsApp) */
class ClientMessage extends Model
{
    protected $fillable = ['client_id', 'kind', 'key', 'data', 'status', 'note', 'sent_at'];

    protected function casts(): array
    {
        return ['data' => 'array', 'sent_at' => 'datetime'];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }
}
