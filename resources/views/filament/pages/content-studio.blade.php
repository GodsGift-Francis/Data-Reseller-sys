<x-filament-panels::page>
    {{ $this->form }}

    @if ($output)
        <x-filament::section heading="Draft" class="mt-6">
            <div class="whitespace-pre-wrap text-sm leading-relaxed">{{ $output }}</div>

            <x-slot name="footerActions">
                <x-filament::button
                    x-on:click="navigator.clipboard.writeText(@js($output))"
                    color="gray"
                >
                    Copy
                </x-filament::button>
            </x-slot>
        </x-filament::section>
    @endif
</x-filament-panels::page>
