<?php

declare(strict_types=1);

namespace App\Services\Providers;

use App\Contracts\DataProvider;
use App\Exceptions\DeliveryException;
use App\Models\Order;
use Illuminate\Support\Facades\Log;

/**
 * One aggregator having a bad hour should not be a full outage. This tries each
 * provider in order until one delivers.
 *
 * The rule that keeps this safe: a permanent failure (bad number, bundle withdrawn,
 * no provider code) is not a provider problem, so it stops the chain immediately.
 * Only a provider being unavailable (transient) is worth trying the next one. Without
 * that distinction, a genuinely bad order would be fired at every upstream in turn,
 * and if any of them has a weak duplicate guard, that is a double load.
 *
 * @param  array<DataProvider>  $providers  primary first
 */
class FailoverDataProvider implements DataProvider
{
    /** @param array<DataProvider> $providers */
    public function __construct(private readonly array $providers)
    {
    }

    public function deliver(Order $order): array
    {
        $last = null;

        foreach ($this->providers as $provider) {
            try {
                $result = $provider->deliver($order);

                if ($result['success']) {
                    return $result;
                }

                /* A soft no from one upstream is worth trying the next. */
                $last = $result;
            } catch (DeliveryException $e) {
                if ($e->permanent) {
                    throw $e;   /* Not a provider problem. Do not shop it around. */
                }

                Log::warning('Provider unavailable, failing over', [
                    'provider' => $provider->name(),
                    'order' => $order->reference,
                    'error' => $e->getMessage(),
                ]);

                $last = ['success' => false, 'reference' => null, 'message' => $e->getMessage()];
            }
        }

        return $last ?? ['success' => false, 'reference' => null, 'message' => 'All providers failed.'];
    }

    public function name(): string
    {
        return 'failover';
    }
}
