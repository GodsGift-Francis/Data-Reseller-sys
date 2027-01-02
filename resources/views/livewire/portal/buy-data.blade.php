<div class="space-y-5">
    {{-- Step 1: Recipient number (dictates the network) --}}
    <div class="datari-card p-5 sm:p-6">
        <div class="flex items-center justify-between gap-2">
            <label for="recipient" class="block text-sm font-bold text-slate-900">
                1. Number to load
            </label>
            <span wire:loading wire:target="recipient" class="inline-flex items-center gap-1.5 text-xs font-medium text-emerald-700">
                <svg class="h-3.5 w-3.5 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                    <circle cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3" class="opacity-25"></circle>
                    <path d="M4 12a8 8 0 0 1 8-8" stroke="currentColor" stroke-width="3" stroke-linecap="round" class="opacity-90"></path>
                </svg>
                Detecting...
            </span>
        </div>

        <div class="relative mt-2">
            <input
                id="recipient"
                type="tel"
                inputmode="tel"
                autocomplete="tel"
                wire:model.live.debounce.350ms="recipient"
                placeholder="024 412 3456"
                class="datari-input pr-12 font-mono text-lg font-semibold tracking-wide tabular-nums"
                aria-describedby="recipient-status"
            >
            @if ($this->detectedNetwork)
                <span class="pointer-events-none absolute inset-y-0 right-3.5 flex items-center text-emerald-700" aria-hidden="true">
                    <svg class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor">
                        <path fill-rule="evenodd" d="M10 18a8 8 0 1 0 0-16 8 8 0 0 0 0 16Zm3.857-9.809a.75.75 0 0 0-1.214-.882l-3.483 4.79-1.88-1.88a.75.75 0 1 0-1.06 1.061l2.5 2.5a.75.75 0 0 0 1.137-.089l4-5.5Z" clip-rule="evenodd" />
                    </svg>
                </span>
            @endif
        </div>

        {{-- The network is detected from the number, never chosen by the buyer.
             Choosing it by hand is how people load MTN data onto a Telecel line. --}}
        <div id="recipient-status" aria-live="polite" class="mt-2.5 min-h-[1.75rem]">
            @if ($this->detectedNetwork)
                <div class="flex flex-wrap items-center gap-2">
                    <x-carrier-badge
                        :code="$this->detectedNetwork->code"
                        :name="$this->detectedNetwork->name"
                        suffix="line detected"
                    />
                    @if ($this->formattedRecipient)
                        <span class="font-mono text-xs font-medium text-slate-600 tabular-nums">{{ $this->formattedRecipient }}</span>
                    @endif
                </div>
            @elseif (strlen(preg_replace('/\D+/', '', $recipient)) > 8)
                <p class="text-sm font-medium text-rose-700">
                    We do not recognise that number. Enter a valid Ghana mobile number (e.g. 024 412 3456).
                </p>
            @else
                <p class="text-xs text-slate-600">
                    Enter your 10-digit Ghana number. We auto-detect MTN, Telecel, or AirtelTigo so you never load the wrong line.
                </p>
            @endif
        </div>

        {{-- Read-only starting prices before a number is typed (no manual network tabs) --}}
        @if (! $this->detectedNetwork && $this->startingPrices->isNotEmpty())
            <div class="mt-4 border-t border-slate-100 pt-4">
                <p class="mb-2 text-xs font-semibold uppercase tracking-wider text-slate-500">Bundles starting from</p>
                <div class="grid grid-cols-3 gap-2">
                    @foreach ($this->startingPrices as $net)
                        <div class="rounded-xl border border-slate-200 bg-slate-50 px-3 py-2.5 text-center">
                            <span class="block text-xs font-bold text-slate-900">{{ $net->name }}</span>
                            <span class="mt-0.5 block text-sm font-semibold text-emerald-700 tabular-nums">
                                GHS {{ number_format($net->min_selling_price_pesewas / 100, 2) }}
                            </span>
                        </div>
                    @endforeach
                </div>
            </div>
        @endif

        <div class="mt-4">
            <label for="buyerName" class="block text-xs font-medium text-slate-600">
                Your name <span class="text-slate-500">(optional, for receipts)</span>
            </label>
            <input
                id="buyerName"
                type="text"
                autocomplete="name"
                wire:model="buyerName"
                placeholder="e.g. Kwame Mensah"
                class="datari-input mt-1.5 py-2.5 text-sm"
            >
        </div>
    </div>

    {{-- Step 2: Bundle selector --}}
    @if ($this->products->isNotEmpty())
        <div class="datari-card p-5 sm:p-6">
            <div class="mb-3.5 flex items-center justify-between gap-2">
                <h2 class="text-sm font-bold text-slate-900">2. Choose a bundle</h2>
                <span class="text-xs font-medium text-slate-600">{{ $this->products->count() }} available</span>
            </div>

            <div class="grid grid-cols-2 gap-2.5 sm:grid-cols-3" role="radiogroup" aria-label="Available data bundles">
                @foreach ($this->products as $product)
                    @php $isSelected = $productId === $product->id; @endphp
                    <button
                        type="button"
                        role="radio"
                        aria-checked="{{ $isSelected ? 'true' : 'false' }}"
                        wire:key="p-{{ $product->id }}"
                        wire:click="$set('productId', {{ $product->id }})"
                        data-selected="{{ $isSelected ? 'true' : 'false' }}"
                        class="datari-bundle-card"
                    >
                        <div class="flex w-full items-start justify-between gap-2">
                            <span class="text-lg font-extrabold leading-tight tracking-tight text-slate-950 tabular-nums">
                                {{ $product->volume_label }}
                            </span>
                            @if ($isSelected)
                                <span class="flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-emerald-700 text-white" aria-hidden="true">
                                    <svg class="h-3 w-3" viewBox="0 0 20 20" fill="currentColor">
                                        <path fill-rule="evenodd" d="M16.704 4.153a.75.75 0 0 1 .143 1.052l-8 10.5a.75.75 0 0 1-1.127.075l-4.5-4.5a.75.75 0 0 1 1.06-1.06l3.894 3.893 7.48-9.817a.75.75 0 0 1 1.05-.143Z" clip-rule="evenodd" />
                                    </svg>
                                </span>
                            @elseif ($product->is_featured)
                                <span class="rounded-full bg-amber-100 px-1.5 py-0.5 text-[10px] font-bold uppercase tracking-wide text-amber-900">
                                    Popular
                                </span>
                            @endif
                        </div>

                        <span class="mt-0.5 text-base font-bold text-emerald-800 tabular-nums">
                            GHS {{ number_format($product->selling_price_pesewas / 100, 2) }}
                        </span>
                        <span class="text-xs font-medium text-slate-600">
                            {{ $product->validity_label }}
                        </span>
                    </button>
                @endforeach
            </div>

            <p class="mt-3.5 text-xs text-slate-600">
                Number ported to a different network? Message us on WhatsApp before paying so we load the right line.
            </p>
        </div>
    @endif

    @if ($error)
        <div role="alert" class="flex items-start gap-2.5 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm font-medium text-rose-800">
            <svg class="mt-0.5 h-4 w-4 shrink-0 text-rose-700" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                <path fill-rule="evenodd" d="M10 18a8 8 0 1 0 0-16 8 8 0 0 0 0 16ZM8.28 7.22a.75.75 0 0 0-1.06 1.06L8.94 10l-1.72 1.72a.75.75 0 1 0 1.06 1.06L10 11.06l1.72 1.72a.75.75 0 1 0 1.06-1.06L11.06 10l1.72-1.72a.75.75 0 0 0-1.06-1.06L10 8.94 8.28 7.22Z" clip-rule="evenodd" />
            </svg>
            <span>{{ $error }}</span>
        </div>
    @endif

    {{-- Step 3: Checkout summary & CTA --}}
    <div class="space-y-2.5">
        @if ($this->selectedProduct && $this->detectedNetwork)
            <div class="flex items-center justify-between gap-3 rounded-xl border border-emerald-200 bg-emerald-50/80 px-4 py-3 text-sm">
                <div class="min-w-0">
                    <span class="font-bold text-slate-900">{{ $this->selectedProduct->volume_label }}</span>
                    <span class="text-slate-600"> for </span>
                    <span class="font-mono font-semibold text-slate-900 tabular-nums">{{ $this->formattedRecipient }}</span>
                </div>
                <span class="shrink-0 font-bold text-emerald-800 tabular-nums">
                    GHS {{ number_format($this->selectedProduct->selling_price_pesewas / 100, 2) }}
                </span>
            </div>
        @endif

        <button
            type="button"
            wire:click="checkout"
            wire:loading.attr="disabled"
            wire:target="checkout"
            @disabled(! $this->selectedProduct)
            class="datari-btn-primary w-full px-5 py-3.5 text-base"
        >
            <span wire:loading.remove wire:target="checkout" class="tabular-nums">
                @if ($this->selectedProduct)
                    Pay GHS {{ number_format($this->selectedProduct->selling_price_pesewas / 100, 2) }} with MoMo
                @else
                    Pay with mobile money
                @endif
            </span>
            <span wire:loading wire:target="checkout" class="inline-flex items-center gap-2">
                <svg class="h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                    <circle cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3" class="opacity-30"></circle>
                    <path d="M4 12a8 8 0 0 1 8-8" stroke="currentColor" stroke-width="3" stroke-linecap="round"></path>
                </svg>
                Opening Paystack checkout...
            </span>
        </button>

        <p class="flex items-center justify-center gap-1.5 text-center text-xs text-slate-600">
            <svg class="h-3.5 w-3.5 text-slate-500" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                <path fill-rule="evenodd" d="M10 1a4.5 4.5 0 0 0-4.5 4.5V9H5a2 2 0 0 0-2 2v6a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-6a2 2 0 0 0-2-2h-.5V5.5A4.5 4.5 0 0 0 10 1Zm3 8V5.5a3 3 0 1 0-6 0V9h6Z" clip-rule="evenodd" />
            </svg>
            <span>Encrypted checkout via Paystack &bull; MTN MoMo, Telecel Cash &amp; AT Money</span>
        </p>
    </div>
</div>
