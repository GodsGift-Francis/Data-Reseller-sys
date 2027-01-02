<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Sprint 1 async delivery. Providers accept first and confirm later, so an
     * order needs to remember who accepted it, when, and how often we have
     * asked since — that is what the poller, the webhook and the timeout use
     * to resolve it exactly once.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            /* Stable provider key: delivery | delivery.secondary | mock. */
            $table->string('delivery_provider')->nullable()->after('provider_reference');
            $table->timestamp('delivery_accepted_at')->nullable()->after('delivery_provider');
            $table->timestamp('delivery_checked_at')->nullable()->after('delivery_accepted_at');
            $table->unsignedInteger('delivery_poll_attempts')->default(0)->after('delivery_checked_at');

            $table->index(['status', 'delivery_accepted_at']);
        });

        Schema::table('products', function (Blueprint $table) {
            /* The provider's network value for this bundle (e.g. DataHub's
               networkKey YELLO / AT_PREMIUM / AT_BIGTIME). Per product, not
               just per network, because AT iShare and BigTime are different
               values on the same network. Null falls back to the Settings
               network map for the product's network. */
            $table->string('provider_network')->nullable()->after('provider_code');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['status', 'delivery_accepted_at']);
            $table->dropColumn([
                'delivery_provider',
                'delivery_accepted_at',
                'delivery_checked_at',
                'delivery_poll_attempts',
            ]);
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('provider_network');
        });
    }
};
