<x-filament-panels::page>
    {{ $this->form }}

    @if ($banner)
        <x-filament::section heading="Banner" class="mt-6">
            <img src="{{ $banner->url() }}" alt="{{ $banner->headline }}" class="mx-auto max-h-[520px] rounded-lg shadow">

            <x-slot name="footerActions">
                <x-filament::button tag="a" href="{{ $banner->url() }}" download color="gray">
                    Download
                </x-filament::button>
            </x-slot>
        </x-filament::section>
    @endif

    <x-filament::section heading="Recent banners" class="mt-6">
        <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
            @foreach (\App\Models\Banner::latest()->limit(8)->get() as $recent)
                <a href="{{ $recent->url() }}" target="_blank" class="block">
                    <img src="{{ $recent->url() }}" alt="{{ $recent->headline }}" class="rounded-lg border border-gray-200">
                </a>
            @endforeach
        </div>
    </x-filament::section>
</x-filament-panels::page>
