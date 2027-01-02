@props([
    'code' => null,
    'name' => '',
    'suffix' => null,
    'size' => 'sm',
])

@php
    $normalized = strtolower((string) $code);
    $chipClass = match ($normalized) {
        'mtn' => 'carrier-chip-mtn',
        'telecel' => 'carrier-chip-telecel',
        'airteltigo', 'at' => 'carrier-chip-airteltigo',
        default => 'carrier-chip-default',
    };
    $dotClass = match ($normalized) {
        'mtn' => 'bg-slate-900',
        'telecel', 'airteltigo', 'at' => 'bg-white',
        default => 'bg-emerald-400',
    };
    $sizeClass = $size === 'xs' ? 'px-2 py-0.5 text-[11px]' : 'px-2.5 py-1 text-xs';
@endphp

<span {{ $attributes->merge(['class' => "carrier-chip {$chipClass} {$sizeClass}"]) }}>
    <span class="h-1.5 w-1.5 rounded-full {{ $dotClass }}" aria-hidden="true"></span>
    <span>{{ $name }}{{ $suffix ? ' ' . $suffix : '' }}</span>
</span>
