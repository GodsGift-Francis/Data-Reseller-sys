<x-layout title="Buy data bundles in Ghana | Datari">
    @php
        $ussd = settings('business.ussd', '*415*13*1226#');
        $ussdTel = 'tel:' . str_replace('#', '%23', (string) $ussd);
    @endphp

    {{-- Focused hero --}}
    <section class="mb-7">
        <div class="flex flex-wrap items-center gap-2">
            <x-carrier-badge code="mtn" name="MTN" size="xs" />
            <x-carrier-badge code="telecel" name="Telecel" size="xs" />
            <x-carrier-badge code="airteltigo" name="AirtelTigo" size="xs" />
        </div>

        <h1 class="mt-3 text-[1.75rem] font-extrabold leading-[1.15] tracking-tight text-slate-950 sm:text-[2.25rem]">
            Buy data. It lands in seconds.
        </h1>
        <p class="mt-2.5 max-w-xl text-base leading-relaxed text-slate-600">
            Non-expiry bundles delivered straight to your line. Pay with Mobile Money — no account needed.
        </p>

        {{-- Trust strip --}}
        <ul class="mt-4 flex flex-wrap gap-x-5 gap-y-2 text-sm font-medium text-slate-700" aria-label="Service guarantees">
            <li class="inline-flex items-center gap-1.5">
                <svg class="h-4 w-4 text-emerald-700" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                    <path fill-rule="evenodd" d="M10 18a8 8 0 1 0 0-16 8 8 0 0 0 0 16Zm3.857-9.809a.75.75 0 0 0-1.214-.882l-3.483 4.79-1.88-1.88a.75.75 0 1 0-1.06 1.061l2.5 2.5a.75.75 0 0 0 1.137-.089l4-5.5Z" clip-rule="evenodd" />
                </svg>
                <span>Instant SMS receipt</span>
            </li>
            <li class="inline-flex items-center gap-1.5">
                <svg class="h-4 w-4 text-emerald-700" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                    <path fill-rule="evenodd" d="M10 18a8 8 0 1 0 0-16 8 8 0 0 0 0 16Zm3.857-9.809a.75.75 0 0 0-1.214-.882l-3.483 4.79-1.88-1.88a.75.75 0 1 0-1.06 1.061l2.5 2.5a.75.75 0 0 0 1.137-.089l4-5.5Z" clip-rule="evenodd" />
                </svg>
                <span>Auto-refund if delivery fails</span>
            </li>
            <li class="inline-flex items-center gap-1.5">
                <svg class="h-4 w-4 text-emerald-700" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                    <path fill-rule="evenodd" d="M10 18a8 8 0 1 0 0-16 8 8 0 0 0 0 16Zm3.857-9.809a.75.75 0 0 0-1.214-.882l-3.483 4.79-1.88-1.88a.75.75 0 1 0-1.06 1.061l2.5 2.5a.75.75 0 0 0 1.137-.089l4-5.5Z" clip-rule="evenodd" />
                </svg>
                <span>Non-expiry bundles</span>
            </li>
        </ul>
    </section>

    {{-- Main checkout flow --}}
    @livewire('portal.buy-data')

    {{-- Secondary trust & omnichannel actions --}}
    <section class="mt-10 grid gap-4 sm:grid-cols-2" aria-label="Order tracking and offline ordering">
        <div id="track-order" class="datari-card scroll-mt-24 p-5">
            <h2 class="text-sm font-bold text-slate-900">Already paid? Track an order</h2>
            <p class="mt-1 text-sm text-slate-600">Enter the reference from your SMS or receipt.</p>
            <form
                class="mt-3.5 flex gap-2"
                onsubmit="event.preventDefault(); const ref = this.reference.value.trim().toUpperCase(); if (ref) window.location.href = '/order/' + encodeURIComponent(ref);"
            >
                <label for="order-ref-input" class="sr-only">Order reference</label>
                <input
                    id="order-ref-input"
                    name="reference"
                    type="text"
                    autocomplete="off"
                    spellcheck="false"
                    placeholder="DTR-AB12CD34"
                    class="datari-input min-w-0 flex-1 py-2.5 font-mono text-sm uppercase"
                    required
                >
                <button
                    type="submit"
                    class="shrink-0 rounded-xl bg-slate-900 px-4 py-2.5 text-sm font-semibold text-white transition hover:bg-slate-800"
                >
                    Check
                </button>
            </form>
        </div>

        <div class="rounded-2xl bg-slate-950 p-5 text-white shadow-sm">
            <p class="text-xs font-semibold uppercase tracking-wider text-emerald-400">Offline &amp; feature phones</p>
            <h2 class="mt-1.5 text-sm font-bold text-white">Low data or no smartphone?</h2>
            <p class="mt-1 text-sm text-slate-300">Buy the exact same bundles on any line by dialling our USSD code.</p>
            <div class="mt-3.5 flex flex-wrap items-center gap-2">
                <a href="{{ $ussdTel }}"
                   class="inline-flex items-center rounded-lg bg-emerald-600 px-3.5 py-2 font-mono text-sm font-semibold text-white transition hover:bg-emerald-500">
                    Dial {{ $ussd }}
                </a>
                <button
                    type="button"
                    data-copied-label="Copied"
                    onclick="window.datariCopy('{{ $ussd }}', this)"
                    class="rounded-lg border border-slate-700 px-3 py-2 text-xs font-semibold text-slate-200 transition hover:border-slate-500 hover:text-white"
                >
                    Copy code
                </button>
            </div>
        </div>
    </section>

    {{-- How it works --}}
    <section class="mt-8 rounded-2xl border border-slate-200 bg-white p-5 sm:p-6" aria-labelledby="how-heading">
        <h2 id="how-heading" class="text-sm font-bold uppercase tracking-wider text-slate-500">How it works</h2>
        <ol class="mt-4 grid gap-4 sm:grid-cols-3">
            <li class="flex gap-3 sm:flex-col sm:gap-2">
                <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-emerald-50 text-xs font-bold text-emerald-800 ring-1 ring-emerald-200">1</span>
                <div>
                    <p class="text-sm font-semibold text-slate-900">Enter the number</p>
                    <p class="mt-0.5 text-sm text-slate-600">We detect the network automatically so it never goes to the wrong carrier.</p>
                </div>
            </li>
            <li class="flex gap-3 sm:flex-col sm:gap-2">
                <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-emerald-50 text-xs font-bold text-emerald-800 ring-1 ring-emerald-200">2</span>
                <div>
                    <p class="text-sm font-semibold text-slate-900">Pick a bundle</p>
                    <p class="mt-0.5 text-sm text-slate-600">See the exact GHS price upfront with non-expiry validity.</p>
                </div>
            </li>
            <li class="flex gap-3 sm:flex-col sm:gap-2">
                <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-emerald-50 text-xs font-bold text-emerald-800 ring-1 ring-emerald-200">3</span>
                <div>
                    <p class="text-sm font-semibold text-slate-900">Approve MoMo</p>
                    <p class="mt-0.5 text-sm text-slate-600">Data loads in seconds, backed by SMS confirmation and auto-refunds.</p>
                </div>
            </li>
        </ol>
    </section>
</x-layout>
