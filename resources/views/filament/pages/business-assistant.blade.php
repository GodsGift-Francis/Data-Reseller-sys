<x-filament-panels::page>
    {{ $this->form }}

    @if ($answer)
        <x-filament::section heading="Answer" class="mt-6">
            <div class="prose prose-sm max-w-none whitespace-pre-wrap dark:prose-invert">{{ $answer }}</div>
        </x-filament::section>
    @endif
</x-filament-panels::page>
