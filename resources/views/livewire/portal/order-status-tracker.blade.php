<div @if ($this->shouldPoll) wire:poll.3s @endif class="space-y-5">
    @php
        $order = $this->order;
        $status = $order->status->value;
        $whatsappDigits = ltrim((string) settings('business.whatsapp', '+233537054673'), '+');
        $supportMessage = rawurlencode("Hi Datari, I need help with order {$order->reference}.");

        $tone = match ($status) {
            'delivered' => [
                'bg' => 'bg-emerald-50 border-emerald-200',
                'text' => 'text-emerald-900',
                'sub' => 'text-emerald-800',
                'iconBg' => 'bg-emerald-700 text-white',
                'title' => 'Delivered',
                'desc' => 'Your data bundle has been loaded onto ' . $this->localRecipient . '.',
                'step' => 3,
            ],
            'paid', 'processing' => [
                'bg' => 'bg-sky-50 border-sky-200',
                'text' => 'text-sky-950',
                'sub' => 'text-sky-800',
                'iconBg' => 'bg-sky-700 text-white',
                'title' => 'Loading your bundle now',
                'desc' => 'Payment confirmed. This page updates automatically — no need to refresh.',
                'step' => 2,
            ],
            'failed' => [
                'bg' => 'bg-rose-50 border-rose-200',
                'text' => 'text-rose-950',
                'sub' => 'text-rose-800',
                'iconBg' => 'bg-rose-700 text-white',
                'title' => 'Something went wrong',
                'desc' => 'Your money is safe. Message us on WhatsApp with the reference below and we will fix it.',
                'step' => 2,
            ],
            'refunded' => [
                'bg' => 'bg-slate-100 border-slate-300',
                'text' => 'text-slate-900',
                'sub' => 'text-slate-700',
                'iconBg' => 'bg-slate-700 text-white',
                'title' => 'Refunded',
                'desc' => 'Delivery could not be completed, so this order was automatically refunded.',
                'step' => 2,
            ],
            default => [
                'bg' => 'bg-amber-50 border-amber-200',
                'text' => 'text-amber-950',
                'sub' => 'text-amber-800',
                'iconBg' => 'bg-amber-600 text-white',
                'title' => 'Awaiting payment',
                'desc' => 'Complete the Mobile Money prompt on your phone to trigger instant delivery.',
                'step' => 1,
            ],
        };
    @endphp

    <div class="datari-card overflow-hidden">
        {{-- Status banner --}}
        <div class="flex items-start gap-3.5 border-b p-5 sm:p-6 {{ $tone['bg'] }}" aria-live="polite">
            <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full {{ $tone['iconBg'] }}" aria-hidden="true">
                @if ($status === 'delivered')
                    <svg class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor">
                        <path fill-rule="evenodd" d="M16.704 4.153a.75.75 0 0 1 .143 1.052l-8 10.5a.75.75 0 0 1-1.127.075l-4.5-4.5a.75.75 0 0 1 1.06-1.06l3.894 3.893 7.48-9.817a.75.75 0 0 1 1.05-.143Z" clip-rule="evenodd" />
                    </svg>
                @elseif (in_array($status, ['paid', 'processing'], true))
                    <svg class="h-5 w-5 animate-spin" viewBox="0 0 24 24" fill="none">
                        <circle cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3" class="opacity-30"></circle>
                        <path d="M4 12a8 8 0 0 1 8-8" stroke="currentColor" stroke-width="3" stroke-linecap="round"></path>
                    </svg>
                @elseif ($status === 'failed')
                    <svg class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor">
                        <path fill-rule="evenodd" d="M10 18a8 8 0 1 0 0-16 8 8 0 0 0 0 16ZM8.28 7.22a.75.75 0 0 0-1.06 1.06L8.94 10l-1.72 1.72a.75.75 0 1 0 1.06 1.06L10 11.06l1.72 1.72a.75.75 0 1 0 1.06-1.06L11.06 10l1.72-1.72a.75.75 0 0 0-1.06-1.06L10 8.94 8.28 7.22Z" clip-rule="evenodd" />
                    </svg>
                @else
                    <svg class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor">
                        <path fill-rule="evenodd" d="M10 18a8 8 0 1 0 0-16 8 8 0 0 0 0 16Zm.75-13a.75.75 0 0 0-1.5 0v5c0 .414.336.75.75.75h4a.75.75 0 0 0 0-1.5h-3.25V5Z" clip-rule="evenodd" />
                    </svg>
                @endif
            </span>
            <div class="min-w-0">
                <h1 class="text-lg font-extrabold tracking-tight {{ $tone['text'] }}">{{ $tone['title'] }}</h1>
                <p class="mt-0.5 text-sm leading-relaxed {{ $tone['sub'] }}">{{ $tone['desc'] }}</p>
            </div>
        </div>

        {{-- 3-step fulfillment progress rail --}}
        <div class="border-b border-slate-100 px-5 py-4 sm:px-6">
            <ol class="grid grid-cols-3 gap-2 text-xs font-semibold" aria-label="Order progress">
                @foreach ([
                    1 => 'Order placed',
                    2 => 'Payment verified',
                    3 => 'Delivered',
                ] as $num => $label)
                    @php
                        $done = $tone['step'] > $num || ($status === 'delivered' && $num === 3);
                        $current = $tone['step'] === $num && $status !== 'delivered';
                    @endphp
                    <li class="flex flex-col gap-1.5">
                        <div class="h-1.5 w-full rounded-full {{ $done ? 'bg-emerald-600' : ($current ? 'bg-sky-500' : 'bg-slate-200') }}"></div>
                        <span class="{{ $done || $current ? 'text-slate-900' : 'text-slate-500' }}">{{ $label }}</span>
                    </li>
                @endforeach
            </ol>
        </div>

        {{-- Receipt details (Selling price ONLY — cost/margin never rendered) --}}
        <dl class="divide-y divide-slate-100 px-5 text-sm sm:px-6">
            <div class="flex items-center justify-between gap-4 py-3.5">
                <dt class="text-slate-600">Reference</dt>
                <dd class="flex items-center gap-2">
                    <span class="font-mono font-bold text-slate-950">{{ $order->reference }}</span>
                    <button
                        type="button"
                        data-copied-label="Copied"
                        onclick="window.datariCopy('{{ $order->reference }}', this)"
                        class="no-print rounded-md border border-slate-200 bg-slate-50 px-2 py-1 text-xs font-semibold text-slate-700 transition hover:bg-slate-100"
                    >
                        Copy
                    </button>
                </dd>
            </div>
            <div class="flex items-center justify-between gap-4 py-3.5">
                <dt class="text-slate-600">Network</dt>
                <dd>
                    <x-carrier-badge :code="$order->product->network->code" :name="$order->product->network->name" size="xs" />
                </dd>
            </div>
            <div class="flex items-center justify-between gap-4 py-3.5">
                <dt class="text-slate-600">Bundle</dt>
                <dd class="text-right font-semibold text-slate-900">{{ $order->product->name }}</dd>
            </div>
            <div class="flex items-center justify-between gap-4 py-3.5">
                <dt class="text-slate-600">Recipient</dt>
                <dd class="font-mono font-semibold text-slate-900 tabular-nums">{{ $this->localRecipient }}</dd>
            </div>
            <div class="flex items-center justify-between gap-4 py-3.5">
                <dt class="text-slate-600">Amount</dt>
                <dd class="text-base font-extrabold text-emerald-800 tabular-nums">
                    GHS {{ number_format($order->selling_price_pesewas / 100, 2) }}
                </dd>
            </div>
        </dl>

        {{-- Action bar --}}
        <div class="no-print flex flex-col gap-2.5 border-t border-slate-100 bg-slate-50/70 p-5 sm:flex-row sm:px-6">
            <a href="{{ route('portal.home') }}" class="datari-btn-primary flex-1 px-4 py-2.5 text-sm">
                Buy another bundle
            </a>
            <button
                type="button"
                onclick="window.print()"
                class="rounded-xl border border-slate-300 bg-white px-4 py-2.5 text-sm font-semibold text-slate-800 transition hover:bg-slate-50"
            >
                Print receipt
            </button>
            <a
                href="https://wa.me/{{ $whatsappDigits }}?text={{ $supportMessage }}"
                target="_blank"
                rel="noopener noreferrer"
                class="inline-flex items-center justify-center rounded-xl border border-slate-300 bg-white px-4 py-2.5 text-sm font-semibold text-slate-800 transition hover:border-emerald-600 hover:text-emerald-700"
            >
                WhatsApp help
            </a>
        </div>
    </div>

    @if ($this->shouldPoll)
        <p class="text-center text-xs text-slate-500">
            Checking live status every 3 seconds &bull; Keep your SMS open for confirmation.
        </p>
    @endif
</div>
