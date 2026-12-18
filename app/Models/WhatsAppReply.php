<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A quick reply of the WhatsApp inbox (the Admin writes them); {name} becomes the client's first name */
class WhatsAppReply extends Model
{
    protected $table = 'whatsapp_replies';

    protected $fillable = ['title', 'body'];
}
