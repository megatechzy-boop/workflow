<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The automatic first answer to a new WhatsApp number (one row; off until the Admin turns it on) */
    public function up(): void
    {
        Schema::create('whatsapp_menu', function (Blueprint $table) {
            $table->id();
            $table->boolean('enabled')->default(false);
            $table->string('greeting', 1000);
            $table->json('buttons'); // up to 3 of {title, answer}
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_menu');
    }
};
