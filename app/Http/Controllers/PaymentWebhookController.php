<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\OrderStatus;
use App\Jobs\DeliverBundleJob;
use App\Models\Order;
use App\Services\OrderService;
use App\Services\PaymentService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

class PaymentWebhookController extends Controller
{
    public function __construct(
        private readonly PaymentService $payments,
        private readonly OrderService $orders,
    ) {
    }

    /**
     * Three things have to be true before a bundle is released, and a webhook is
     * only the first of them:
     *   1. the signature is really Paystack's
     *   2. the order exists and is still pending
     *   3. the reference, GHS currency and amount match the quoted order
     * Anyone can POST to this URL. The signature and the amount check are what
     * stop a forged callback from giving away 50GB.
     */
    public function paystack(Request $request): Response
    {
        $payload = $request->getContent();

        if (! $this->payments->isValidWebhookSignature(
            $payload,
            $request->header('x-paystack-signature'),
            $request->header('paystack-signature'),
        )) {
            Log::warning('Rejected Paystack webhook: bad signature', ['ip' => $request->ip()]);

            return response('Invalid signature', 401);
        }

        $event = $request->json('event');
        $data = $request->json('data', []);

        if ($event !== 'charge.success') {
            return response('Ignored', 200);
        }

        $order = Order::where('reference', $data['reference'] ?? '')->first();

        if (! $order) {
            Log::warning('Paystack webhook for unknown order', ['reference' => $data['reference'] ?? null]);

            return response('Unknown order', 200);   // 200, or Paystack will retry forever
        }

        /* Idempotent: Paystack retries, and a replayed webhook must not double-deliver. */
        if ($order->status !== OrderStatus::Pending) {
            return response('Already processed', 200);
        }

        $amount = filter_var($data['amount'] ?? null, FILTER_VALIDATE_INT);

        if ($amount === false || $amount !== $order->selling_price_pesewas) {
            Log::error('Paystack amount mismatch', [
                'order' => $order->reference,
                'expected' => $order->selling_price_pesewas,
                'received' => $data['amount'] ?? null,
            ]);

            return response('Amount mismatch', 200);
        }

        if (($data['status'] ?? '') !== 'success'
            || ($data['currency'] ?? '') !== 'GHS'
            || ! hash_equals($order->reference, (string) ($data['reference'] ?? ''))) {
            Log::error('Paystack transaction details did not match the order', [
                'order' => $order->reference,
                'currency' => $data['currency'] ?? null,
                'status' => $data['status'] ?? null,
            ]);

            return response('Transaction details mismatch', 200);
        }

        /* Only the request that actually flips pending to paid may queue delivery.
           If the browser callback beat us to it, markPaid returns false and we stop. */
        if ($this->orders->markPaid($order, $data['reference'])) {
            DeliverBundleJob::dispatch($order->id);
        }

        return response('OK', 200);
    }
}
