<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\OrderStatus;
use App\Models\Order;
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
    public function __invoke(): JsonResponse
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
            $stuck = Order::whereIn('status', [OrderStatus::Paid->value, OrderStatus::Processing->value])
                ->where('paid_at', '<', now()->subMinutes(10))
                ->whereNull('refunded_at')
                ->count();
        } catch (Throwable $e) {
            // database check above already reported this
        }

        $checks['undelivered_paid_orders'] = $stuck;

        $healthy = $checks['database'] === 'ok'
            && $checks['cache'] === 'ok'
            && $stuck === 0;

        return response()->json(
            ['status' => $healthy ? 'ok' : 'degraded', 'checks' => $checks],
            $healthy ? 200 : 503,
        );
    }
}
