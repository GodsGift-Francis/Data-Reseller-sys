<x-layout title="Order {{ $order->reference }} | Datari">
    @php
        $tone = match ($order->status->value) {
            'delivered' => ['bg-emerald-50', 'text-emerald-700', 'Delivered'],
            'paid', 'processing' => ['bg-sky-50', 'text-sky-700', 'Paid. Loading your bundle now.'],
            'failed' => ['bg-rose-50', 'text-rose-700', 'Something went wrong'],
            'refunded' => ['bg-slate-100', 'text-slate-700', 'Refunded'],
            default => ['bg-amber-50', 'text-amber-700', 'Awaiting payment'],
        };
    @endphp

    <div class="rounded-xl border border-slate-200 bg-white p-6">
        <div class="{{ $tone[0] }} {{ $tone[1] }} mb-5 rounded-lg px-4 py-3 text-sm font-medium">
            {{ $tone[2] }}
        </div>

        <dl class="space-y-3 text-sm">
            <div class="flex justify-between"><dt class="text-slate-500">Reference</dt><dd class="font-mono font-medium">{{ $order->reference }}</dd></div>
            <div class="flex justify-between"><dt class="text-slate-500">Bundle</dt><dd class="font-medium">{{ $order->product->name }}</dd></div>
            <div class="flex justify-between"><dt class="text-slate-500">Number</dt><dd class="font-medium">{{ $order->recipient_msisdn }}</dd></div>
            {{-- Selling price only. The cost of this bundle is never rendered here. --}}
            <div class="flex justify-between"><dt class="text-slate-500">Paid</dt><dd class="font-semibold">GHS {{ number_format($order->selling_price_pesewas / 100, 2) }}</dd></div>
        </dl>

        @if ($order->status->value === 'failed')
            <p class="mt-5 text-sm text-slate-600">
                Your money is safe. Message us on WhatsApp with the reference above and we will fix it.
            </p>
        @endif
    </div>

    <p class="mt-6 text-center">
        <a href="{{ route('portal.home') }}" class="text-sm font-medium text-emerald-700 hover:underline">Buy another bundle</a>
    </p>
</x-layout>
