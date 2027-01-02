<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_conversations', function (Blueprint $table) {
            $table->id();
            $table->string('wa_id', 20)->unique();       // the sender's WhatsApp number
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->string('state', 30)->default('idle'); // idle, awaiting_number, awaiting_bundle, awaiting_payment
            $table->json('context')->nullable();         // in-flight selection
            $table->timestamp('last_message_at')->nullable();
            $table->timestamps();
        });

        Schema::create('whatsapp_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('whatsapp_conversation_id')->constrained()->cascadeOnDelete();
            $table->string('wa_message_id')->nullable()->unique();  // dedupe Meta's retries
            $table->string('direction', 10);              // inbound, outbound
            $table->text('body')->nullable();
            $table->json('payload')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_messages');
        Schema::dropIfExists('whatsapp_conversations');
    }
};
