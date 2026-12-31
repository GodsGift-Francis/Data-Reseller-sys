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
use App\Services\SettingsService;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

class BuyData extends Component
{
    #[Computed]
    public function orderingAvailable(): bool
    {
        $settings = app(SettingsService::class);

        return (bool) $settings->get('orders.enabled', true)
            && in_array($settings->get('delivery.driver', 'mock'), ['korba', 'datasitebuilder'], true);
    }

    public ?int $networkId = null;

    public ?int $productId = null;

    public string $bundleSearch = '';

    public string $recipient = '';

    public string $buyerName = '';

    public ?string $error = null;

    #[Locked]
    public bool $reviewing = false;

    #[Locked]
    public ?int $reviewedPrice = null;

    public function updated(string $property): void
    {
        if ($property === 'bundleSearch') {
            $this->productId = null;
            $this->reviewing = false;
            $this->reviewedPrice = null;
            unset($this->products, $this->selectedProduct);
        }
        if (in_array($property, ['recipient', 'buyerName', 'productId', 'networkId'], true)) {
            $this->reviewing = false;
            $this->reviewedPrice = null;
            $this->error = null;
            $this->resetValidation();
        }
        if ($property === 'recipient') {
            unset($this->detectedNetwork, $this->products, $this->selectedProduct);
            $detected = $this->detectedNetwork;
            if ($detected) {
                if ($this->selectedProduct?->network_id !== $detected->id) {
                    $this->productId = null;
                    unset($this->selectedProduct);
                }
                $this->networkId = $detected->id;
            }
        }
    }

    public function browseNetwork(int $id): void
    {
        Network::active()->findOrFail($id);
        $this->networkId = $id;
        $this->bundleSearch = '';
        $this->productId = null;
        $this->updated('networkId');
        unset($this->products, $this->selectedProduct);
    }

    public function clearFilters(): void
    {
        $this->networkId = null;
        $this->bundleSearch = '';
        $this->productId = null;
        $this->updated('networkId');
        unset($this->products, $this->selectedProduct);
    }
    public function selectProduct(int $id): void
    {
        $product = $this->products->firstWhere('id', $id);
        abort_unless($product, 404);
        $this->productId = $product->id;
        $this->updated('productId');
        unset($this->selectedProduct);
    }

    public function clearSelection(): void
    {
        $this->productId = null;
        $this->updated('productId');
        unset($this->selectedProduct);
    }

    #[Computed]
    public function networks()
    {
        return Network::active()->orderBy('sort_order')->get();
    }

    /**
     * Browsing is available before entering a phone number. Checkout still checks
     * the recipient against the bundle's network on the server.
     */
    #[Computed]
    public function products()
    {
        return Product::with('network')
            ->active()
            ->whereHas('network', fn ($query) => $query->active())
            ->when($this->networkId, fn ($query) => $query->where('network_id', $this->networkId))
            ->when(trim($this->bundleSearch) !== '', function ($query): void {
                $term = mb_strtolower(trim($this->bundleSearch));
                if (preg_match('/^(\d+(?:\.\d+)?)\s*(gb|mb)$/i', $term, $size)) {
                    $volume = (int) round((float) $size[1] * (strtolower($size[2]) === 'gb' ? 1000 : 1));
                    $query->where('volume_mb', $volume);
                    return;
                }
                $query->where(function ($query) use ($term): void {
                    $query->whereRaw('LOWER(name) LIKE ?', ['%'.$term.'%'])
                        ->orWhereHas('network', fn ($network) => $network->whereRaw('LOWER(name) LIKE ?', ['%'.$term.'%']));
                });
            })
            ->orderBy('network_id')->orderBy('volume_mb')
            ->get();
    }

    #[Computed]
    public function selectedProduct(): ?Product
    {
        return $this->productId ? Product::with('network')->active()
            ->whereHas('network', fn ($query) => $query->active())->find($this->productId) : null;
    }

    public function review(MsisdnService $msisdns): void
    {
        $this->error = null;
        $this->reviewing = false;
        $this->validate([
            'recipient' => ['required', 'string', 'max:30'],
            'buyerName' => ['nullable', 'string', 'max:120'],
            'productId' => ['required', 'integer'],
        ]);
        $number = $msisdns->normalise($this->recipient);
        $product = $this->selectedProduct;
        if (! $product || ! $number || Network::forMsisdn($number)?->id !== $product->network_id) {
            $this->error = 'Choose an available bundle and enter a valid Ghana number on the same network.';
            return;
        }
        $this->reviewedPrice = $product->selling_price_pesewas;
        $this->reviewing = true;
    }

    public function editDetails(): void
    {
        $this->reviewing = false;
        $this->reviewedPrice = null;
        $this->error = null;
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

        if (! $this->reviewing) {
            $this->error = 'Review your bundle and recipient before continuing to payment.';
            return null;
        }

        if (! $payments->isConfigured()) {
            $this->error = 'Online payment is not available yet. Please contact support for help.';
            return null;
        }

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

        $product = Product::with('network')->active()
            ->whereHas('network', fn ($query) => $query->active())->find($this->productId);

        if (! $product || $product->selling_price_pesewas !== $this->reviewedPrice) {
            $this->reviewing = false;
            $this->error = 'This bundle has changed. Choose it again and review the current price.';
            return null;
        }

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

        try {
            $checkout = $payments->initialise($order, route('portal.callback'));
        } catch (\Illuminate\Http\Client\RequestException|\Illuminate\Http\Client\ConnectionException $e) {
            report($e);
            $this->error = 'Payment could not be opened. No payment has been confirmed. Please try again later.';
            return null;
        }

        return redirect()->away($checkout['authorization_url']);
    }

    public function render()
    {
        return view('livewire.portal.buy-data');
    }
}
