<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Money is stored in pesewas as integers. Never floats.
     *
     * base_price_pesewas is the cost. It is never exposed on any customer-facing
     * surface. That rule is enforced in three independent places so a single
     * careless blade or API change cannot leak it:
     *   1. Product::$hidden
     *   2. ProductResource column + form field gated on the super_admin role
     *   3. ProductResource (API) omits it entirely
     */
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('network_id')->constrained()->cascadeOnDelete();
            $table->string('sku')->unique();
            $table->string('name');
            $table->unsignedInteger('volume_mb');                // 1000 MB = 1 GB
            $table->unsignedSmallInteger('validity_days')->default(0);  // 0 = non-expiry
            $table->unsignedInteger('base_price_pesewas');       // cost, hidden
            $table->unsignedInteger('selling_price_pesewas');    // the only price shown
            $table->boolean('is_active')->default(true);
            $table->boolean('is_featured')->default(false);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->text('description')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['network_id', 'is_active']);
            $table->index('volume_mb');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('products');
    }
};
