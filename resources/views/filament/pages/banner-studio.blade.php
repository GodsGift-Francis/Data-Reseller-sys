<x-filament-panels::page>
    {{ $this->form }}

    @if ($banner)
        <x-filament::section heading="Generated banner" description="Live price pulled straight from your catalogue." class="mt-6">
            <div class="flex justify-center rounded-xl bg-slate-950/5 p-4 dark:bg-white/5">
                <img
                    src="{{ $banner->url() }}"
                    alt="{{ $banner->headline }}"
                    class="max-h-[520px] rounded-xl shadow-lg ring-1 ring-black/10"
                >
            </div>

            <x-slot name="footerActions">
                <x-filament::button tag="a" href="{{ $banner->url() }}" download color="primary" icon="heroicon-o-arrow-down-tray">
                    Download JPG
                </x-filament::button>
                <x-filament::button tag="a" href="{{ $banner->url() }}" target="_blank" color="gray" icon="heroicon-o-arrow-top-right-on-square">
                    Open full size
                </x-filament::button>
            </x-slot>
        </x-filament::section>
    @endif

    @php $recentBanners = \App\Models\Banner::latest()->limit(8)->get(); @endphp

    <x-filament::section heading="Recent banners" class="mt-6">
        @if ($recentBanners->isEmpty())
            <div class="rounded-xl border border-dashed border-gray-300 px-4 py-10 text-center dark:border-gray-700">
                <p class="text-sm font-medium text-gray-700 dark:text-gray-200">No banners generated yet</p>
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Pick a bundle and preset above, then click Generate banner.</p>
            </div>
        @else
            <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                @foreach ($recentBanners as $recent)
                    <a href="{{ $recent->url() }}" target="_blank" class="group relative block overflow-hidden rounded-xl border border-gray-200 bg-gray-100 dark:border-gray-700 dark:bg-gray-900">
                        <img src="{{ $recent->url() }}" alt="{{ $recent->headline }}" class="aspect-square w-full object-cover transition duration-200 group-hover:scale-[1.03]">
                        <span class="block truncate px-2.5 py-2 text-xs font-medium text-gray-700 dark:text-gray-300">
                            {{ $recent->headline }}
                        </span>
                    </a>
                @endforeach
            </div>
        @endif
    </x-filament::section>
</x-filament-panels::page>
