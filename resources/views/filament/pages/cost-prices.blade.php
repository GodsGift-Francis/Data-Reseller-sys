<x-filament-panels::page>
    <x-filament::section>
        <div class="flex items-start gap-3">
            <span class="mt-0.5 inline-flex h-2 w-2 shrink-0 rounded-full bg-amber-500" aria-hidden="true"></span>
            <p class="text-sm leading-relaxed text-gray-600 dark:text-gray-300">
                Profit reporting, the dashboard, and the AI assistant read these owner-only cost prices.
                Until supplier costs are filled in, every bundle reads as <strong>100% margin</strong>.
                Cost prices are never exposed on the customer portal or public API.
            </p>
        </div>
    </x-filament::section>

    {{ $this->form }}
</x-filament-panels::page>
