<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('refunded_at')->nullable()->after('delivered_at');
            $table->string('refund_reference')->nullable()->after('refunded_at');
            $table->text('refund_reason')->nullable()->after('refund_reference');
            $table->unsignedTinyInteger('delivery_attempts')->default(0)->after('failure_reason');
            $table->string('provider_reference')->nullable()->after('delivery_attempts');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn([
                'refunded_at', 'refund_reference', 'refund_reason',
                'delivery_attempts', 'provider_reference',
            ]);
        });
    }
};
