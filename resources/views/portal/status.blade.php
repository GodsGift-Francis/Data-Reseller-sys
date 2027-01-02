<x-layout title="Order {{ $order->reference }} | Datari" description="Live delivery status and receipt for your Datari data bundle order.">
    @livewire('portal.order-status-tracker', ['reference' => $order->reference])
</x-layout>
