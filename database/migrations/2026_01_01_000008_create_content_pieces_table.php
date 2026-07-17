<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('content_pieces', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 30);          // caption, sms, whatsapp_broadcast, ad_copy
            $table->string('platform', 30)->nullable();  // facebook, instagram, tiktok, x, whatsapp
            $table->string('title')->nullable();
            $table->text('body');
            $table->json('meta')->nullable();    // prompt, model, tokens
            $table->string('status', 20)->default('draft');   // draft, approved, published
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('content_pieces');
    }
};
