<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Auto menu: a new number's first message gets a greeting with up to 3 buttons; a tapped button gets its answer (no AI) */
class WhatsAppMenu extends Model
{
    /** WhatsApp's limits */
    public const BUTTONS = 3;

    public const TITLE_MAX = 20;

    protected $table = 'whatsapp_menu';

    protected $fillable = ['enabled', 'greeting', 'buttons'];

    protected $attributes = ['enabled' => false];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'buttons' => 'array'];
    }

    /** The saved menu, or (never saved yet) a ready text that is off */
    public static function current(): self
    {
        return static::first() ?? new self([
            'greeting' => 'Hi {name}, welcome to '.config('business.name').'. What do you need? Tap a button below.',
            'buttons' => [
                ['title' => 'Packages', 'answer' => 'Please send us your business name, your city and what you need (posts, reels or ads). Our team will share the right package and price here.'],
                ['title' => 'Website / App', 'answer' => 'Please tell us what kind of website or app you need, and share any site you like. Our team will reply here with the details.'],
                ['title' => 'Talk to team', 'answer' => 'Thank you. Our team will reply to you here shortly. You can also write your question now.'],
            ],
        ]);
    }
}
