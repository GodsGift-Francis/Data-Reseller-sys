@props([
    'title' => 'Datari — Instant Ghana Data Bundles',
    'description' => 'Buy non-expiry MTN, Telecel, and AirtelTigo data bundles in Ghana. Pay with Mobile Money. Instant SMS receipt and automatic refund protection.',
])
@php
    $whatsappRaw = settings('business.whatsapp', '+233537054673');
    $whatsappDigits = ltrim((string) $whatsappRaw, '+');
    $ussd = settings('business.ussd', '*415*13*1226#');
    $ussdTel = 'tel:' . str_replace('#', '%23', (string) $ussd);
    $brandName = settings('business.name', 'Datari');
    $ogImage = asset('images/og-image.png');
@endphp
<!DOCTYPE html>
<html lang="en" class="h-full scroll-smooth">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#047857">
    <title>{{ $title }}</title>
    <meta name="description" content="{{ $description }}">
    <link rel="canonical" href="{{ url()->current() }}">

    {{-- Icons & PWA manifest --}}
    <link rel="icon" type="image/svg+xml" href="{{ asset('favicon.svg') }}">
    <link rel="apple-touch-icon" sizes="180x180" href="{{ asset('images/apple-touch-icon.png') }}">
    <link rel="manifest" href="{{ asset('site.webmanifest') }}">

    {{-- Open Graph & Twitter Card --}}
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="{{ $brandName }}">
    <meta property="og:title" content="{{ $title }}">
    <meta property="og:description" content="{{ $description }}">
    <meta property="og:url" content="{{ url()->current() }}">
    <meta property="og:image" content="{{ $ogImage }}">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="{{ $title }}">
    <meta name="twitter:description" content="{{ $description }}">
    <meta name="twitter:image" content="{{ $ogImage }}">

    {{-- Lightweight webfont loading with crisp system fallbacks --}}
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=JetBrains+Mono:wght@500;600&display=swap" rel="stylesheet">

    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles

    {{-- Structured Data for Search --}}
    <script type="application/ld+json">
        {!! json_encode([
            '@context' => 'https://schema.org',
            '@type' => 'Service',
            'name' => $brandName . ' Data Bundles',
            'description' => $description,
            'areaServed' => [
                '@type' => 'Country',
                'name' => 'Ghana',
            ],
            'provider' => [
                '@type' => 'Organization',
                'name' => $brandName,
                'url' => url('/'),
                'logo' => asset('images/icon-512.png'),
            ],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) !!}
    </script>
</head>
<body class="flex min-h-full flex-col bg-slate-50 text-slate-900 antialiased">
    <a href="#main-content" class="skip-link">Skip to content</a>

    <header class="sticky top-0 z-30 border-b border-slate-200/80 bg-white/90 backdrop-blur-md">
        <div class="mx-auto flex max-w-3xl items-center justify-between gap-3 px-4 py-3.5 sm:px-6">
            <a href="{{ route('portal.home') }}" class="inline-flex items-center focus-visible:rounded-lg" aria-label="{{ $brandName }} home">
                <x-brand-logo variant="light" size="md" />
            </a>

            <nav class="flex items-center gap-2 sm:gap-3" aria-label="Primary navigation">
                <a href="{{ route('portal.home') }}#track-order"
                   class="hidden rounded-lg px-2.5 py-1.5 text-sm font-medium text-slate-600 transition hover:bg-slate-100 hover:text-slate-900 sm:inline-flex">
                    Track order
                </a>
                <a href="https://wa.me/{{ $whatsappDigits }}"
                   target="_blank"
                   rel="noopener noreferrer"
                   class="inline-flex items-center gap-1.5 rounded-lg bg-emerald-700 px-3 py-2 text-sm font-semibold text-white shadow-sm transition hover:bg-emerald-800">
                    <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                        <path d="M12.04 2C6.58 2 2.13 6.45 2.13 11.91c0 1.75.46 3.45 1.32 4.95L2 22l5.25-1.38c1.45.79 3.08 1.21 4.79 1.21 5.46 0 9.91-4.45 9.91-9.91C21.95 6.45 17.5 2 12.04 2Zm5.79 14.12c-.24.67-1.42 1.29-1.97 1.37-.5.07-1.15.1-1.85-.12-.43-.14-.98-.32-1.69-.62-2.98-1.29-4.92-4.29-5.07-4.49-.15-.2-1.21-1.61-1.21-3.07 0-1.46.77-2.18 1.04-2.48.27-.3.6-.37.8-.37.2 0 .4 0 .57.01.18.01.43-.07.67.51.24.59.84 2.04.91 2.19.07.15.12.32.02.52-.1.2-.15.32-.3.5-.15.17-.32.39-.45.52-.15.15-.3.31-.13.6.17.3.77 1.27 1.65 2.06 1.13 1.01 2.09 1.32 2.38 1.47.3.15.47.12.64-.07.17-.2.74-.87.94-1.16.2-.3.4-.25.67-.15.27.1 1.73.82 2.03.97.3.15.5.22.57.35.07.12.07.72-.17 1.39Z"/>
                    </svg>
                    <span>WhatsApp</span>
                </a>
            </nav>
        </div>
    </header>

    <main id="main-content" class="mx-auto w-full max-w-3xl flex-1 px-4 py-7 sm:px-6 sm:py-10">
        {{ $slot }}
    </main>

    <footer class="mt-auto border-t border-slate-200 bg-white">
        <div class="mx-auto max-w-3xl px-4 py-8 sm:px-6">
            <div class="flex flex-col items-center justify-between gap-5 text-center sm:flex-row sm:text-left">
                <div class="space-y-2">
                    <x-brand-logo variant="light" size="sm" />
                    <p class="text-sm text-slate-600">
                        Instant prepaid data for MTN, Telecel &amp; AirtelTigo across Ghana.
                    </p>
                </div>

                <div class="flex flex-col items-center gap-2 sm:items-end">
                    <span class="text-xs font-semibold uppercase tracking-wider text-slate-500">No internet? Dial USSD</span>
                    <div class="flex items-center gap-2">
                        <a href="{{ $ussdTel }}"
                           class="inline-flex items-center rounded-lg border border-slate-200 bg-slate-50 px-3 py-1.5 font-mono text-sm font-semibold text-slate-900 transition hover:border-emerald-600 hover:text-emerald-700">
                            {{ $ussd }}
                        </a>
                        <button
                            type="button"
                            data-copied-label="Copied"
                            onclick="window.datariCopy('{{ $ussd }}', this)"
                            class="rounded-lg border border-slate-200 bg-white px-2.5 py-1.5 text-xs font-semibold text-slate-700 transition hover:bg-slate-50"
                        >
                            Copy
                        </button>
                    </div>
                </div>
            </div>

            <div class="mt-6 flex flex-col items-center justify-between gap-2 border-t border-slate-100 pt-5 text-xs text-slate-500 sm:flex-row">
                <p>&copy; {{ date('Y') }} {{ $brandName }}. Secured by Paystack Mobile Money.</p>
                <div class="flex items-center gap-4">
                    <a href="{{ route('portal.home') }}#track-order" class="font-medium text-slate-600 hover:text-emerald-700 hover:underline">Track order</a>
                    <a href="https://wa.me/{{ $whatsappDigits }}" target="_blank" rel="noopener noreferrer" class="font-medium text-slate-600 hover:text-emerald-700 hover:underline">Support</a>
                </div>
            </div>
        </div>
    </footer>

    @livewireScripts
</body>
</html>
