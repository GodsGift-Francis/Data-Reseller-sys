<?php

declare(strict_types=1);

namespace App\Services\Providers;

use App\Contracts\DataProvider;
use App\Enums\DeliveryState;
use App\Exceptions\DeliveryException;
use App\Models\Order;
use Illuminate\Support\Facades\Log;

/**
 * A secondary supplier may be tried only after explicit proof that the preceding
 * supplier did not accept a purchase. Accepted, uncertain and legacy responses stop
 * the chain; generic network failures are not evidence that failover is safe.
 *
 * @param  array<DataProvider>  $providers  primary first
 */
class FailoverDataProvider implements DataProvider
{
    /** @param array<DataProvider> $providers */
    public function __construct(private readonly array $providers) {}

    public function deliver(Order $order): array
    {
        $last = null;

        foreach ($this->providers as $provider) {
            try {
                $result = $provider->deliver($order);

                $result['provider'] = $result['provider'] ?? $provider->name();
                if (DeliveryState::fromResult($result) !== DeliveryState::Retryable) {
                    return $result; // Accepted, unknown and legacy success must not be sent elsewhere.
                }

                /* A soft no from one upstream is worth trying the next. */
                $last = $result;
            } catch (DeliveryException $e) {
                if ($e->permanent) {
                    throw $e;   /* Not a provider problem. Do not shop it around. */
                }

                if (! $e->safeToRetry) {
                    return ['state' => 'unknown', 'success' => false, 'reference' => null,
                        'message' => 'Supplier outcome is uncertain. Reconcile before retry.', 'provider' => $provider->name()];
                }

                Log::warning('Provider unavailable, failing over', [
                    'provider' => $provider->name(),
                    'order' => $order->reference,
                    'error' => $e->getMessage(),
                ]);

                $last = ['state' => 'retryable', 'success' => false, 'reference' => null, 'message' => 'No purchase accepted.', 'provider' => $provider->name()];
            }
        }

        return $last ?? ['state' => 'rejected', 'success' => false, 'reference' => null, 'message' => 'No providers configured.'];
    }

    public function name(): string
    {
        return 'failover';
    }
}
