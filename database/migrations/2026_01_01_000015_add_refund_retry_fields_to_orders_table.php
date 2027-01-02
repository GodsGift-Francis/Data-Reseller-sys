<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * F1: a failed refund call must not strand the customer. These fields let
     * the retry sweep back off, alert the owner after repeated failures, and
     * text the customer once that their refund is being sorted (F6).
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->unsignedInteger('refund_attempts')->default(0)->after('refund_reason');
            $table->timestamp('refund_last_attempt_at')->nullable()->after('refund_attempts');
            $table->timestamp('refund_alerted_at')->nullable()->after('refund_last_attempt_at');
            $table->timestamp('refund_delay_notified_at')->nullable()->after('refund_alerted_at');

            $table->index(['status', 'refunded_at']);
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['status', 'refunded_at']);
            $table->dropColumn([
                'refund_attempts',
                'refund_last_attempt_at',
                'refund_alerted_at',
                'refund_delay_notified_at',
            ]);
        });
    }
};
