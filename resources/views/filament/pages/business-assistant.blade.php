<x-filament-panels::page>
    {{ $this->form }}

    @if ($answer)
        <x-filament::section heading="Answer" class="mt-6">
            <div class="whitespace-pre-wrap rounded-xl border border-gray-200 bg-gray-50 p-4 text-sm leading-relaxed text-gray-900 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-100">{{ $answer }}</div>
        </x-filament::section>
    @else
        <x-filament::section class="mt-6">
            <div class="rounded-xl border border-dashed border-gray-300 px-4 py-8 text-center dark:border-gray-700">
                <p class="text-sm font-medium text-gray-700 dark:text-gray-200">Ask about sales, bundles, or margins</p>
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">The assistant uses live store context to help you decide what to promote.</p>
            </div>
        </x-filament::section>
    @endif
</x-filament-panels::page>
