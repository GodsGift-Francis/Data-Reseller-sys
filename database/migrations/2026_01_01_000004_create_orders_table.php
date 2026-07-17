<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Prices are snapshotted at order time. A price change next month must never
     * rewrite what a customer was charged last month.
     */
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 20)->unique();        // SDG-XXXXXXXX
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->string('recipient_msisdn', 13);           // may differ from buyer
            $table->string('status', 20)->index();
            $table->string('channel', 20)->index();
            $table->unsignedInteger('base_price_pesewas');     // snapshot, hidden
            $table->unsignedInteger('selling_price_pesewas');  // snapshot, shown
            $table->string('payment_reference')->nullable()->index();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->text('failure_reason')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('orders');
    }
};
