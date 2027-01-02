<?php

declare(strict_types=1);

namespace App\Livewire\Portal;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Services\MsisdnService;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * @property-read Order $order
 * @property-read bool $shouldPoll
 * @property-read string $localRecipient
 */
class OrderStatusTracker extends Component
{
    public string $reference;

    public function mount(string $reference): void
    {
        $this->reference = strtoupper(trim($reference));
    }

    #[Computed]
    public function order(): Order
    {
        return Order::with('product.network')
            ->where('reference', $this->reference)
            ->firstOrFail();
    }

    #[Computed]
    public function shouldPoll(): bool
    {
        return in_array($this->order->status, [
            OrderStatus::Pending,
            OrderStatus::Paid,
            OrderStatus::Processing,
        ], true);
    }

    #[Computed]
    public function localRecipient(): string
    {
        $local = app(MsisdnService::class)->toLocal($this->order->recipient_msisdn);

        return strlen($local) === 10
            ? substr($local, 0, 3).' '.substr($local, 3, 3).' '.substr($local, 6, 4)
            : $this->order->recipient_msisdn;
    }

    public function render()
    {
        return view('livewire.portal.order-status-tracker');
    }
}
