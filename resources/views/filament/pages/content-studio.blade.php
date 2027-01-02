<x-filament-panels::page>
    {{ $this->form }}

    @if ($output)
        <x-filament::section heading="Generated draft" description="Review before posting or sending to customers." class="mt-6">
            <div class="whitespace-pre-wrap rounded-xl border border-gray-200 bg-gray-50 p-4 text-sm leading-relaxed text-gray-900 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-100">{{ $output }}</div>

            <x-slot name="footerActions">
                <x-filament::button
                    x-data="{ copied: false }"
                    x-on:click="navigator.clipboard.writeText(@js($output)); copied = true; setTimeout(() => copied = false, 1800)"
                    color="primary"
                    icon="heroicon-o-clipboard-document"
                >
                    <span x-show="!copied">Copy draft</span>
                    <span x-show="copied" x-cloak>Copied!</span>
                </x-filament::button>
            </x-slot>
        </x-filament::section>
    @else
        <x-filament::section class="mt-6">
            <div class="rounded-xl border border-dashed border-gray-300 px-4 py-8 text-center dark:border-gray-700">
                <p class="text-sm font-medium text-gray-700 dark:text-gray-200">Ready to draft promo copy</p>
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Select a bundle and platform above, then click Generate.</p>
            </div>
        </x-filament::section>
    @endif
</x-filament-panels::page>
