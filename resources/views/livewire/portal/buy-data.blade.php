<div class="space-y-6">
    <div class="rounded-xl border border-slate-200 bg-white p-5">
        <label for="recipient" class="block text-sm font-medium text-slate-700">
            Number to load
        </label>
        <input
            id="recipient"
            type="tel"
            inputmode="tel"
            wire:model.live.debounce.400ms="recipient"
            placeholder="024 412 3456"
            class="mt-1 w-full rounded-lg border-slate-300 text-lg focus:border-emerald-500 focus:ring-emerald-500"
        >

        {{-- The network is detected from the number, never chosen by the buyer.
             Choosing it by hand is how people load MTN data onto a Telecel line. --}}
        @if ($this->detectedNetwork)
            <p class="mt-2 text-sm font-medium" style="color: {{ $this->detectedNetwork->brand_color }}">
                {{ $this->detectedNetwork->name }} line detected
            </p>
        @elseif (strlen($recipient) > 8)
            <p class="mt-2 text-sm text-rose-600">We do not recognise that number.</p>
        @endif

        <input
            type="text"
            wire:model="buyerName"
            placeholder="Your name (optional)"
            class="mt-3 w-full rounded-lg border-slate-300 focus:border-emerald-500 focus:ring-emerald-500"
        >
    </div>

    @if ($this->products->isNotEmpty())
        <div class="rounded-xl border border-slate-200 bg-white p-5">
            <h2 class="mb-3 text-sm font-medium text-slate-700">Choose a bundle</h2>

            <div class="grid grid-cols-2 gap-2 sm:grid-cols-3">
                @foreach ($this->products as $product)
                    <button
                        type="button"
                        wire:key="p-{{ $product->id }}"
                        wire:click="$set('productId', {{ $product->id }})"
                        @class([
                            'rounded-lg border p-3 text-left transition',
                            'border-emerald-600 bg-emerald-50 ring-1 ring-emerald-600' => $productId === $product->id,
                            'border-slate-200 hover:border-slate-300' => $productId !== $product->id,
                        ])
                    >
                        <span class="block text-base font-semibold">{{ $product->volume_label }}</span>
                        <span class="block text-sm text-slate-600">GHS {{ number_format($product->selling_price_pesewas / 100, 2) }}</span>
                        <span class="block text-xs text-slate-400">{{ $product->validity_label }}</span>
                    </button>
                @endforeach
            </div>
        </div>
    @endif

    @if ($error)
        <div class="rounded-lg bg-rose-50 p-3 text-sm text-rose-700">{{ $error }}</div>
    @endif

    <button
        type="button"
        wire:click="checkout"
        wire:loading.attr="disabled"
        @disabled(! $productId)
        class="w-full rounded-lg bg-emerald-600 px-4 py-3 text-base font-semibold text-white hover:bg-emerald-700 disabled:cursor-not-allowed disabled:bg-slate-300"
    >
        <span wire:loading.remove wire:target="checkout">Pay with mobile money</span>
        <span wire:loading wire:target="checkout">Opening checkout...</span>
    </button>
</div>
