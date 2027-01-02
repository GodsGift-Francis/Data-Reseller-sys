<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Services\SettingsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * A health check that only says "the web server is up" tells you nothing you did
 * not already know from the fact that it answered. This one asks the questions
 * that actually matter for this business:
 *
 *   Can we reach the database and Redis?
 *   Are there paid orders that have not been delivered?
 *
 * The second is the one that costs money. Point your uptime monitor here.
 */
class HealthController extends Controller
{
    public function __invoke(SettingsService $settings): JsonResponse
    {
        $checks = [];

        try {
            DB::select('SELECT 1');
            $checks['database'] = 'ok';
        } catch (Throwable $e) {
            $checks['database'] = 'failing';
        }

        try {
            Cache::store()->put('health', '1', 10);
            $checks['cache'] = Cache::store()->get('health') === '1' ? 'ok' : 'failing';
        } catch (Throwable $e) {
            $checks['cache'] = 'failing';
        }

        $stuck = 0;

        try {
            /* Paid-but-never-started is stuck after 10 minutes. Processing is
               only stuck once it outlives the async confirmation timeout —
               slow-but-accepted is normal for these providers. */
            $pollTimeout = max(1, (int) $settings->get('delivery.poll_timeout_minutes', 90));

            $stuck = Order::whereNull('refunded_at')
                ->where(function ($query) use ($pollTimeout): void {
                    $query->where(function ($q): void {
                        $q->where('status', OrderStatus::Paid->value)
                            ->where('paid_at', '<', now()->subMinutes(10));
                    })->orWhere(function ($q) use ($pollTimeout): void {
                        $q->where('status', OrderStatus::Processing->value)
                            ->where('delivery_accepted_at', '<', now()->subMinutes($pollTimeout));
                    });
                })
                ->count();
        } catch (Throwable $e) {
            // database check above already reported this
        }

        $checks['undelivered_paid_orders'] = $stuck;

        /* Refunds in flight at Paystack are normal for a while; only stale
           ones (past refunds.pending_alert_hours) degrade health. */
        $refundPending = 0;
        $staleRefundPending = 0;

        try {
            $alertHours = max(1, (int) $settings->get('refunds.pending_alert_hours', 72));
            $refundPending = Order::where('status', OrderStatus::RefundPending->value)->count();
            $staleRefundPending = Order::where('status', OrderStatus::RefundPending->value)
                ->where('refund_requested_at', '<', now()->subHours($alertHours))
                ->count();
        } catch (Throwable $e) {
            // database check above already reported this
        }

        $checks['refund_pending_orders'] = $refundPending;
        $checks['stale_refund_pending_orders'] = $staleRefundPending;

        $healthy = $checks['database'] === 'ok'
            && $checks['cache'] === 'ok'
            && $stuck === 0
            && $staleRefundPending === 0;

        return response()->json(
            ['status' => $healthy ? 'ok' : 'degraded', 'checks' => $checks],
            $healthy ? 200 : 503,
        );
    }
}
