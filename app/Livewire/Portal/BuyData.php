<?php

declare(strict_types=1);

namespace App\Livewire\Portal;

use App\Enums\OrderChannel;
use App\Exceptions\OrdersClosedException;
use App\Models\Customer;
use App\Models\Network;
use App\Models\Product;
use App\Services\MsisdnService;
use App\Services\OrderService;
use App\Services\PaymentService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * @property-read Collection<int, Network> $networks
 * @property-read Collection<int, Network> $startingPrices
 * @property-read Collection<int, Product> $products
 * @property-read Network|null $detectedNetwork
 * @property-read string $formattedRecipient
 * @property-read Product|null $selectedProduct
 */
class BuyData extends Component
{
    public ?int $networkId = null;

    public ?int $productId = null;

    public string $recipient = '';

    public string $buyerName = '';

    public ?string $error = null;

    /**
     * Clear any previously picked bundle if the buyer changes the recipient number
     * to a different carrier, preventing stale cross-network selections.
     */
    public function updatedRecipient(string $value): void
    {
        $this->error = null;

        $msisdn = app(MsisdnService::class)->normalise($value);
        $detected = $msisdn !== '' ? Network::forMsisdn($msisdn) : null;

        if ($this->productId !== null && (! $detected || $detected->id !== $this->networkId)) {
            $this->productId = null;
        }

        $this->networkId = $detected?->id;
    }

    #[Computed]
    public function networks(): Collection
    {
        return Network::active()->orderBy('sort_order')->get();
    }

    /**
     * Read-only lowest selling price per active carrier so first-time visitors
     * see transparent pricing before typing a number. Strictly no cost/margin fields.
     */
    #[Computed]
    public function startingPrices(): Collection
    {
        return Network::active()
            ->orderBy('sort_order')
            ->withMin(['products as min_selling_price_pesewas' => fn ($q) => $q->active()], 'selling_price_pesewas')
            ->get()
            ->filter(fn (Network $n) => $n->min_selling_price_pesewas !== null)
            ->values();
    }

    /**
     * Products are filtered to the recipient's network, not the buyer's choice of
     * tab. The commonest costly mistake in this business is loading an MTN bundle
     * onto a Telecel line, so the number decides the network, not the customer.
     */
    #[Computed]
    public function products(): Collection
    {
        $msisdn = app(MsisdnService::class)->normalise($this->recipient);

        $network = $msisdn !== '' ? Network::forMsisdn($msisdn) : null;

        if (! $network) {
            return collect();
        }

        return Product::with('network')
            ->active()
            ->where('network_id', $network->id)
            ->orderBy('volume_mb')
            ->get();
    }

    #[Computed]
    public function detectedNetwork(): ?Network
    {
        $msisdn = app(MsisdnService::class)->normalise($this->recipient);

        return $msisdn !== '' ? Network::forMsisdn($msisdn) : null;
    }

    #[Computed]
    public function formattedRecipient(): string
    {
        $msisdn = app(MsisdnService::class)->normalise($this->recipient);
        if ($msisdn === '') {
            return '';
        }

        $local = app(MsisdnService::class)->toLocal($msisdn);

        return trim(substr($local, 0, 3).' '.substr($local, 3, 3).' '.substr($local, 6, 4));
    }

    #[Computed]
    public function selectedProduct(): ?Product
    {
        if (! $this->productId) {
            return null;
        }

        return $this->products->firstWhere('id', $this->productId);
    }

    public function checkout(MsisdnService $msisdns, OrderService $orders, PaymentService $payments)
    {
        $this->error = null;

        /* Creating a pending order costs nothing, which is exactly why it needs a
           limit: without one, anyone can spray thousands of them and poison every
           conversion figure you have. */
        $key = 'checkout:'.request()->ip();

        if (RateLimiter::tooManyAttempts($key, maxAttempts: 8)) {
            $this->error = 'Too many attempts. Wait a minute and try again.';

            return null;
        }

        RateLimiter::hit($key, decaySeconds: 60);

        $this->validate([
            'recipient' => ['required', 'string'],
            'productId' => ['required', 'integer', 'exists:products,id'],
        ]);

        $msisdn = $msisdns->normalise($this->recipient);

        if ($msisdn === '') {
            $this->error = 'That is not a valid Ghana number. Use the 024... form.';

            return null;
        }

        $product = Product::with('network')->findOrFail($this->productId);

        /* The guard that stops the expensive mistake: bundle network must match the line. */
        $lineNetwork = Network::forMsisdn($msisdn);

        if (! $lineNetwork || $lineNetwork->id !== $product->network_id) {
            $this->error = 'That bundle is for '.$product->network->name
                .' but the number is not on '.$product->network->name.'.';

            return null;
        }

        $customer = Customer::firstOrCreate(
            ['msisdn' => $msisdn],
            ['name' => $this->buyerName ?: null],
        );

        try {
            $order = $orders->place($customer, $product, $msisdn, OrderChannel::Portal);
        } catch (OrdersClosedException $e) {
            $this->error = $e->getMessage();

            return null;
        }

        $checkout = $payments->initialise($order, route('portal.callback'));

        return redirect()->away($checkout['authorization_url']);
    }

    public function render()
    {
        return view('livewire.portal.buy-data');
    }
}
