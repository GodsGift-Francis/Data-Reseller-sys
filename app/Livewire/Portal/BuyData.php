<?php

declare(strict_types=1);

namespace App\Livewire\Portal;

use App\Enums\OrderChannel;
use App\Models\Customer;
use App\Models\Network;
use App\Models\Product;
use App\Services\MsisdnService;
use App\Services\OrderService;
use App\Services\PaymentService;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Computed;
use Livewire\Component;

class BuyData extends Component
{
    public ?int $networkId = null;

    public ?int $productId = null;

    public string $recipient = '';

    public string $buyerName = '';

    public ?string $error = null;

    #[Computed]
    public function networks()
    {
        return Network::active()->orderBy('sort_order')->get();
    }

    /**
     * Products are filtered to the recipient's network, not the buyer's choice of
     * tab. The commonest costly mistake in this business is loading an MTN bundle
     * onto a Telecel line, so the number decides the network, not the customer.
     */
    #[Computed]
    public function products()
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

    public function checkout(MsisdnService $msisdns, OrderService $orders, PaymentService $payments)
    {
        $this->error = null;

        /* Creating a pending order costs nothing, which is exactly why it needs a
           limit: without one, anyone can spray thousands of them and poison every
           conversion figure you have. */
        $key = 'checkout:' . request()->ip();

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
            $this->error = 'That bundle is for ' . $product->network->name
                . ' but the number is not on ' . $product->network->name . '.';

            return null;
        }

        $customer = Customer::firstOrCreate(
            ['msisdn' => $msisdn],
            ['name' => $this->buyerName ?: null],
        );

        try {
            $order = $orders->place($customer, $product, $msisdn, OrderChannel::Portal);
        } catch (\App\Exceptions\OrdersClosedException $e) {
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
