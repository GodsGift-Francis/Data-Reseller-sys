<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\DeliveryState;
use App\Enums\OrderStatus;
use App\Jobs\ReconcileKorbaOrderJob;
use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class KorbaWebhookController extends Controller
{
    /** The callback is only a reconciliation trigger; its query status is never trusted. */
    public function handle(Request $request): Response
    {
        $transactionId = $request->query('transaction_id');

        if (! is_string($transactionId) || ! preg_match('/^[A-Za-z0-9_-]{1,100}$/', $transactionId)) {
            return response('Ignored', 200);
        }

        $order = Order::query()
            ->where('reference', $transactionId)
            ->where('delivery_provider', 'korba')
            ->where('status', OrderStatus::Processing->value)
            ->whereIn('delivery_state', [DeliveryState::Accepted->value, DeliveryState::Unknown->value])
            ->first();

        if ($order) {
            ReconcileKorbaOrderJob::dispatch($order->id);
        }

        return response('OK', 200);
    }
}
