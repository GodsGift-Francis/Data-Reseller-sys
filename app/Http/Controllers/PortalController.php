<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\OrderStatus;
use App\Jobs\DeliverBundleJob;
use App\Models\Order;
use App\Services\OrderService;
use App\Services\PaymentService;
use Illuminate\Http\Request;
use Illuminate\View\View;

class PortalController extends Controller
{
    public function track(Request $request): \Illuminate\Http\RedirectResponse
    {
        $validated = $request->validate(['reference' => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9-]+$/']]);

        return redirect()->route('portal.status', ['reference' => $validated['reference']]);
    }

    public function home(): View
    {
        return view('portal.home');
    }

    /**
     * The browser callback is a convenience, not the source of truth. The webhook
     * is. This route verifies with Paystack directly and is written to be safe if
     * the webhook already ran (or has not run yet).
     */
    public function callback(Request $request, PaymentService $payments, OrderService $orders): View
    {
        $reference = $request->string('reference')->toString();

        $order = Order::with('product.network')->where('reference', $reference)->firstOrFail();

        if ($order->status === OrderStatus::Pending) {
            $payment = $payments->verify($reference);
            $amount = filter_var($payment['amount'] ?? null, FILTER_VALIDATE_INT);

            if (($payment['status'] ?? '') === 'success'
                && ($payment['currency'] ?? '') === 'GHS'
                && ($payment['reference'] ?? '') === $order->reference
                && $amount !== false
                && $amount === $order->selling_price_pesewas) {
                /* The webhook usually wins this race; dispatch only if we did. */
                if ($orders->markPaid($order, $reference)) {
                    DeliverBundleJob::dispatch($order->id);
                }
                $order->refresh();
            }
        }

        return view('portal.status', ['order' => $order]);
    }

    public function status(string $reference): View
    {
        $order = Order::with('product.network')->where('reference', $reference)->firstOrFail();

        return view('portal.status', ['order' => $order]);
    }
}
