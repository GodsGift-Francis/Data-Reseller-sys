<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ $title ?? 'Datari' }}</title>
<meta name="description" content="Your everyday data shop. Compare Ghana data bundles, review your recipient and follow your order.">
<link rel="icon" type="image/svg+xml" href="{{ asset('favicon.svg') }}">
<link rel="apple-touch-icon" href="{{ asset('images/apple-touch-icon.png') }}">
<link rel="manifest" href="{{ asset('site.webmanifest') }}">
@vite(['resources/css/app.css', 'resources/js/app.js'])
@livewireStyles
</head>
<body class="antialiased">
<a class="skip-link" href="#main">Skip to content</a>
<header class="site-header"><div class="shell nav-row">
<a class="wordmark" href="{{ route('portal.home') }}" aria-label="Datari home"><x-brand-logo size="md" /></a>
<nav aria-label="Main navigation"><a href="{{ route('portal.home') }}#bundles">Buy data</a><a href="{{ route('portal.home') }}#track">Track order</a><a href="{{ route('portal.home') }}#help">Help</a></nav>
<a class="nav-contact" href="{{ route('portal.home') }}#help">Let’s talk <span aria-hidden="true">↗</span></a>
</div></header>
<main id="main" class="shell">{{ $slot }}</main>
<footer class="site-footer"><div class="shell footer-grid"><div><a class="wordmark" href="{{ route('portal.home') }}"><x-brand-logo size="sm" /></a><p>A little data. A lot of possibility.</p></div><div><strong>Here when you need us</strong><p>Keep your order reference for support.</p><a href="{{ route('portal.home') }}#help">Get help with an order ↗</a></div></div><div class="shell footer-bottom"><span>© {{ date('Y') }} Datari</span><span>Made for everyday connection in Ghana.</span></div></footer>
@livewireScripts
</body></html>
