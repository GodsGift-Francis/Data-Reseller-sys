<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('delivery_state', 20)->nullable()->index();
            $table->string('delivery_provider')->nullable();
            $table->timestamp('delivery_submitted_at')->nullable();
            $table->text('delivery_message')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn([
            'delivery_state', 'delivery_provider', 'delivery_submitted_at', 'delivery_message',
        ]));
    }
};
