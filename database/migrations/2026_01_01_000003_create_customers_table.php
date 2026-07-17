<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('msisdn', 13)->unique();       // E.164, +233XXXXXXXXX
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->boolean('whatsapp_opt_in')->default(false);
            $table->unsignedInteger('orders_count')->default(0);
            $table->unsignedBigInteger('lifetime_value_pesewas')->default(0);
            $table->timestamp('last_ordered_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customers');
    }
};
