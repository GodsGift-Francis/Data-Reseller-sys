<x-layout title="Order {{ $order->reference }} | Datari">
    @php
        [$heading, $description] = match ($order->status->value) {
            'delivered' => ['Your bundle is delivered.', 'Delivery has been confirmed. Thank you for choosing Datari.'],
            'paid' => ['Payment received.', 'Your order is waiting for delivery processing. You do not need to pay again.'],
            'processing' => ['We’re checking your delivery.', 'Your payment is confirmed. Delivery is not confirmed yet. Keep this reference and avoid placing a duplicate order.'],
            'failed' => ['Your order needs attention.', 'Delivery could not be completed. Contact support with your reference to check the next step.'],
            'refunded' => ['Refund recorded.', 'A refund has been recorded for this order. Contact support if it has not appeared with your payment provider.'],
            default => ['Waiting for payment confirmation.', 'If you have already paid, refresh this page shortly. Do not pay again while confirmation is pending.'],
        };
    @endphp
    <section class="mx-auto max-w-xl space-y-5 py-4">
        <p class="eyebrow">Your Datari order</p>
        <h1>{{ $heading }}</h1>
        <p class="text-sm leading-relaxed text-slate-600" role="status">{{ $description }}</p>
        <div class="datari-card p-5 sm:p-6">
            <h2 class="text-lg font-semibold">Order progress</h2>
            <ol class="my-4 space-y-3 text-sm" aria-label="Order progress">
                @foreach ([
                    ['Payment confirmed', $order->paid_at !== null],
                    ['Delivery confirmed', $order->delivered_at !== null],
                ] as [$label, $complete])
                    <li><span class="font-medium">{{ $label }}</span> · {{ $complete ? 'Complete' : 'Not confirmed' }}</li>
                @endforeach
            </ol>
            <dl>
                <div class="receipt-row"><dt>Order reference</dt><dd class="font-mono">{{ $order->reference }}</dd></div>
                <div class="receipt-row"><dt>Bundle</dt><dd>{{ $order->product->name }}</dd></div>
                <div class="receipt-row"><dt>Recipient</dt><dd>{{ substr($order->recipient_msisdn, 0, 3) }}••••{{ substr($order->recipient_msisdn, -3) }}</dd></div>
                <div class="receipt-row"><dt>{{ $order->paid_at ? 'Order amount' : 'Amount due' }}</dt><dd>GHS {{ number_format($order->selling_price_pesewas / 100, 2) }}</dd></div>
                <div class="receipt-row"><dt>Status</dt><dd>{{ $order->status->label() }}</dd></div>
                @if ($order->refunded_at)
                    <div class="receipt-row"><dt>Refund recorded</dt><dd>{{ $order->refunded_at->format('d M Y') }}</dd></div>
                @endif
            </dl>
            <p class="mt-5 text-xs text-slate-500">Keep this reference and order link. Your number is partially hidden for privacy.</p>
        </div>
        <div class="flex flex-wrap gap-3">
            <a class="datari-btn-primary px-4 py-3 text-sm" href="{{ route('portal.status', $order->reference) }}">Refresh status ↻</a>
            <a class="rounded-xl border border-slate-300 bg-white px-4 py-3 text-sm font-semibold text-slate-700 hover:bg-slate-50" href="{{ route('portal.home') }}#help">Get order help ↗</a>
            <a class="rounded-xl border border-slate-300 bg-white px-4 py-3 text-sm font-semibold text-slate-700 hover:bg-slate-50" href="{{ route('portal.home') }}#bundles">Browse bundles</a>
        </div>
    </section>
</x-layout>
