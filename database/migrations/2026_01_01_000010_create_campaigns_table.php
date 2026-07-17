<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('campaigns', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('channel', 20);        // whatsapp, social
            $table->string('status', 20)->default('draft'); // draft, scheduled, sending, sent, failed
            $table->string('audience', 30)->default('all'); // all, lapsed, opted_in, high_value
            $table->string('template_name')->nullable();    // WhatsApp requires an approved template
            $table->text('body')->nullable();
            $table->foreignId('banner_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('scheduled_for')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->unsignedInteger('recipients_count')->default(0);
            $table->unsignedInteger('sent_count')->default(0);
            $table->unsignedInteger('failed_count')->default(0);
            $table->timestamps();
        });

        Schema::create('social_posts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campaign_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('content_piece_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('banner_id')->nullable()->constrained()->nullOnDelete();
            $table->string('platform', 30);
            $table->string('status', 20)->default('queued');  // queued, published, failed
            $table->timestamp('scheduled_for')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_posts');
        Schema::dropIfExists('campaigns');
    }
};
