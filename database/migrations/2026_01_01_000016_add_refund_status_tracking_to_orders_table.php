<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sprint 2 Paystack test-drill finding: a refund Paystack *accepts* is only
 * pending at the processor. If it later fails, nothing noticed — the order
 * was already marked refunded. These fields track the provider refund
 * (id, our reference, status) so refund.* webhooks and the polling sweep can
 * resolve it: processed -> refunded, failed -> back into the retry sweep.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->string('refund_provider_id')->nullable()->after('refund_delay_notified_at');
            $table->string('refund_provider_reference')->nullable()->after('refund_provider_id');
            $table->string('refund_status')->nullable()->after('refund_provider_reference');
            $table->timestamp('refund_requested_at')->nullable()->after('refund_status');
            $table->timestamp('refund_checked_at')->nullable()->after('refund_requested_at');
            $table->text('refund_failure_reason')->nullable()->after('refund_checked_at');
            $table->index(['status', 'refund_status']);
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropIndex(['status', 'refund_status']);
            $table->dropColumn([
                'refund_provider_id',
                'refund_provider_reference',
                'refund_status',
                'refund_requested_at',
                'refund_checked_at',
                'refund_failure_reason',
            ]);
        });
    }
};
