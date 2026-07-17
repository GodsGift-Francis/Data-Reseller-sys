<!DOCTYPE html>
<html lang="en" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title ?? 'Datari' }}</title>
    <meta name="description" content="Buy MTN, Telecel and AirtelTigo data bundles in Ghana. Instant delivery.">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles
</head>
<body class="h-full bg-slate-50 text-slate-900 antialiased">
    <header class="border-b border-slate-200 bg-white">
        <div class="mx-auto flex max-w-3xl items-center justify-between px-4 py-4">
            <a href="{{ route('portal.home') }}" class="text-lg font-semibold tracking-tight">
                Da<span class="text-emerald-600">tari</span>
            </a>
            <a href="https://wa.me/{{ ltrim(settings('business.whatsapp', '+233537054673'), '+') }}"
               class="rounded-lg bg-emerald-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-emerald-700">
                WhatsApp
            </a>
        </div>
    </header>

    <main class="mx-auto max-w-3xl px-4 py-8">
        {{ $slot }}
    </main>

    <footer class="mx-auto max-w-3xl px-4 py-10 text-center text-sm text-slate-500">
        <p>Dial <span class="font-mono font-semibold text-slate-700">{{ settings('business.ussd', '*415*13*1226#') }}</span> to buy on any phone.</p>
        <p class="mt-1">&copy; {{ date('Y') }} Datari</p>
    </footer>

    @livewireScripts
</body>
</html>
