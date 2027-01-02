@props([
    'variant' => 'light',
    'showText' => true,
    'size' => 'md',
])

@php
    $isDark = $variant === 'dark';
    $markBg = $isDark ? '#059669' : '#047857';
    $chevron = $isDark ? '#A7F3D0' : '#6EE7B7';
    $daColor = $isDark ? 'text-white' : 'text-slate-950';
    $tariColor = $isDark ? 'text-emerald-400' : 'text-emerald-700';
    $iconSize = match ($size) {
        'sm' => 'h-7 w-7',
        'lg' => 'h-10 w-10',
        default => 'h-8 w-8',
    };
    $textSize = match ($size) {
        'sm' => 'text-base',
        'lg' => 'text-2xl',
        default => 'text-xl',
    };
@endphp

<span {{ $attributes->merge(['class' => 'inline-flex items-center gap-2.5 select-none']) }}>
    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 40 40" class="{{ $iconSize }} shrink-0" fill="none" aria-hidden="true">
        <rect width="40" height="40" rx="10" fill="{{ $markBg }}" />
        <path d="M11 10.5H19.5C25.299 10.5 30 14.7533 30 20C30 25.2467 25.299 29.5 19.5 29.5H11V10.5Z" stroke="#FFFFFF" stroke-width="3.2" stroke-linejoin="round" />
        <path d="M17.5 16.5L22 20L17.5 23.5" stroke="{{ $chevron }}" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" />
    </svg>
    @if ($showText)
        <span class="{{ $textSize }} font-extrabold tracking-tight leading-none {{ $daColor }}">Da<span class="{{ $tariColor }}">tari</span></span>
    @endif
</span>
