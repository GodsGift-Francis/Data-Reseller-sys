<div class="space-y-6" id="bundles">
    @if (settings('business.delivery_notice'))
        <p class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900" role="status">{{ settings('business.delivery_notice') }}</p>
    @endif
    @if (! $this->orderingAvailable)
        <p class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900" role="status">You can browse bundles now. Online ordering is temporarily unavailable. Please check back later.</p>
    @endif
    <ol class="flex flex-wrap items-center gap-3 text-sm font-medium text-slate-500" aria-label="Purchase steps">
        <li @if (! $reviewing) aria-current="step" class="text-emerald-700" @endif>1. Choose a bundle</li>
        <li aria-hidden="true">/</li>
        <li @if ($reviewing) aria-current="step" class="text-emerald-700" @endif>2. Review details</li>
        <li aria-hidden="true">/</li><li>3. Pay securely</li>
    </ol>
    @if (! $reviewing)
        <section class="rounded-2xl border border-slate-200 bg-white p-5 sm:p-6" aria-labelledby="catalog-heading">
            <div class="mb-5 flex items-center justify-between gap-3"><h2 id="catalog-heading" class="text-xl font-semibold">Find your bundle</h2><span class="text-sm text-slate-500">{{ $this->products->count() }} available</span></div>
            <div class="mb-5 flex flex-wrap gap-2" aria-label="Browse by network">
                @foreach ($this->networks as $network)
                    <button type="button" wire:click="browseNetwork({{ $network->id }})" aria-pressed="{{ $networkId === $network->id ? 'true' : 'false' }}"
                        @class(['rounded-full border px-4 py-2 text-sm font-semibold focus-visible:outline-2 focus-visible:outline-emerald-600', 'border-emerald-700 bg-emerald-700 text-white' => $networkId === $network->id, 'border-slate-200 text-slate-600 hover:border-emerald-600' => $networkId !== $network->id])>{{ $network->name }}</button>
                @endforeach
            </div>
            <div class="mb-5">
                <label for="bundle-search" class="block text-sm font-medium text-slate-700">Search bundles</label>
                <input id="bundle-search" type="search" maxlength="80" wire:model.live.debounce.400ms="bundleSearch" placeholder="Try MTN or 5GB" class="mt-2 w-full rounded-lg border border-slate-300 px-3 py-2">
            </div>
            @if ($networkId || trim($bundleSearch) !== '')
                <button type="button" wire:click="clearFilters" class="mb-4 text-sm font-medium text-emerald-800 underline underline-offset-4">Clear filters</button>
            @endif
            <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4">
                @forelse ($this->products as $product)
                    <button type="button" wire:key="bundle-{{ $product->id }}" wire:click="selectProduct({{ $product->id }})" aria-pressed="{{ $productId === $product->id ? 'true' : 'false' }}"
                        @class(['rounded-xl border p-4 text-left transition focus-visible:outline-2 focus-visible:outline-emerald-600', 'border-emerald-600 bg-emerald-50 ring-1 ring-emerald-600' => $productId === $product->id, 'border-slate-200 hover:border-emerald-500 hover:bg-slate-50' => $productId !== $product->id])>
                        <span class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $product->network->name }}</span>
                        <span class="mt-2 block text-2xl font-semibold tracking-tight">{{ $product->volume_label }}</span>
                        <span class="mt-1 block text-sm text-slate-500">{{ $product->validity_label }}</span>
                        <span class="mt-4 block font-semibold text-emerald-800">GHS {{ number_format($product->selling_price_pesewas / 100, 2) }}</span>
                        <span class="mt-2 block text-xs font-medium text-emerald-700">{{ $productId === $product->id ? 'Selected' : 'Choose bundle →' }}</span>
                    </button>
                @empty
                    <p class="col-span-full py-8 text-center text-slate-500">No bundles are available for this network right now. Check another network or contact support.</p>
                @endforelse
            </div>
        </section>
        @if ($this->selectedProduct)
            <section class="rounded-2xl border border-emerald-200 bg-emerald-50 p-5" aria-label="Selected bundle">
                <p class="text-sm font-medium text-emerald-800">Selected bundle</p>
                <div class="mt-2 flex flex-wrap items-center justify-between gap-3">
                    <p class="font-semibold">{{ $this->selectedProduct->network->name }} · {{ $this->selectedProduct->volume_label }} · {{ $this->selectedProduct->validity_label }}</p>
                    <p class="text-lg font-semibold text-emerald-800">GHS {{ number_format($this->selectedProduct->selling_price_pesewas / 100, 2) }}</p>
                </div>
                <button type="button" wire:click="clearSelection" class="mt-3 text-sm font-medium text-emerald-800 underline">Clear selection</button>
            </section>
        @endif
        <section class="rounded-2xl border border-slate-200 bg-white p-5 sm:p-6" aria-labelledby="recipient-heading">
            <h2 id="recipient-heading" class="mb-4 text-xl font-semibold">Who is the data for?</h2>
            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <label for="recipient" class="block text-sm font-medium">Recipient phone number</label>
                    <input id="recipient" type="tel" inputmode="tel" autocomplete="tel" maxlength="30" wire:model.live.debounce.400ms="recipient" placeholder="024 412 3456" aria-describedby="recipient-help" aria-invalid="{{ $errors->has('recipient') ? 'true' : 'false' }}" class="mt-2 w-full rounded-lg border border-slate-300 px-3 py-3 focus:outline-emerald-600">
                    <p id="recipient-help" class="mt-2 text-xs text-slate-500">Enter the number that should receive the data. We check it against the bundle’s network before payment.</p>
                    @error('recipient') <p class="mt-2 text-sm text-rose-700" role="alert">{{ $message }}</p> @enderror
                    @if ($this->detectedNetwork)
                        <p class="mt-2 text-sm font-medium text-emerald-700">{{ $this->detectedNetwork->name }} prefix detected. Confirm the recipient’s current network.</p>
                    @elseif (strlen($recipient) > 8)
                        <p class="mt-2 text-sm text-rose-700">We could not match this number to an available network.</p>
                    @endif
                </div>
                <div>
                    <label for="buyer-name" class="block text-sm font-medium">Your name <span class="font-normal text-slate-500">(optional)</span></label>
                    <input id="buyer-name" type="text" autocomplete="name" maxlength="120" wire:model.blur="buyerName" placeholder="How should we address you?" class="mt-2 w-full rounded-lg border border-slate-300 px-3 py-3 focus:outline-emerald-600">
                    @error('buyerName') <p class="mt-2 text-sm text-rose-700" role="alert">{{ $message }}</p> @enderror
                </div>
            </div>
            @error('productId') <p class="mt-3 text-sm text-rose-700" role="alert">Choose a bundle to continue.</p> @enderror
        </section>
    @else
        <section class="rounded-2xl border border-emerald-200 bg-white p-6" aria-labelledby="review-heading">
            <h2 id="review-heading" tabindex="-1" x-init="$nextTick(() => { $el.scrollIntoView({block: 'start'}); $el.focus({preventScroll: true}); })" class="text-xl font-semibold">Review your order</h2><p class="mt-2 text-sm text-slate-500">Check the recipient carefully before paying.</p>
            @if ($this->selectedProduct)
                <dl class="my-6 space-y-4">
                    <div class="flex justify-between gap-4"><dt class="text-slate-500">Network</dt><dd class="font-medium">{{ $this->selectedProduct->network->name }}</dd></div>
                    <div class="flex justify-between gap-4"><dt class="text-slate-500">Bundle</dt><dd class="font-medium">{{ $this->selectedProduct->volume_label }} · {{ $this->selectedProduct->validity_label }}</dd></div>
                    <div class="flex justify-between gap-4"><dt class="text-slate-500">Recipient</dt><dd class="font-mono font-medium">{{ $recipient }}</dd></div>
                    <div class="flex justify-between gap-4 border-t border-slate-100 pt-4"><dt class="font-semibold">Total</dt><dd class="text-xl font-semibold text-emerald-800">GHS {{ number_format($reviewedPrice / 100, 2) }}</dd></div>
                </dl>
            @endif
            <button type="button" wire:click="editDetails" class="text-sm font-semibold text-emerald-700 underline underline-offset-4">Edit bundle or recipient</button>
        </section>
    @endif
    @if ($error) <div class="rounded-xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-800" role="alert">{{ $error }}</div> @endif
    <button type="button" wire:click="{{ $reviewing ? 'checkout' : 'review' }}" wire:loading.attr="disabled" @disabled(! $productId) class="w-full rounded-xl bg-emerald-700 px-5 py-4 font-semibold text-white hover:bg-emerald-800 focus-visible:outline-2 focus-visible:outline-emerald-600 disabled:cursor-not-allowed disabled:bg-slate-300">
        <span wire:loading.remove wire:target="review,checkout">{{ $reviewing ? 'Continue to secure payment →' : 'Review order →' }}</span><span wire:loading wire:target="review,checkout">Please wait…</span>
    </button>
    <div wire:loading wire:target="review,checkout" class="progress-panel" role="status" aria-live="polite"><strong>{{ $reviewing ? 'Opening payment…' : 'Checking your order…' }}</strong><p>Please keep this page open. Your payment and delivery will be confirmed separately.</p></div>
    <p class="text-center text-xs text-slate-500">Payment is confirmed by the payment provider. Keep your order reference for support.</p>
</div>
