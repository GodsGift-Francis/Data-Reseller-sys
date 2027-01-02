<?php

declare(strict_types=1);

namespace App\Services\Providers;

use App\Contracts\DataProvider;
use App\Enums\DeliveryState;
use App\Exceptions\DeliveryException;
use App\Models\Order;
use Illuminate\Support\Facades\Log;

/**
 * One aggregator having a bad hour should not be a full outage. This tries each
 * provider in order until one delivers — or accepts.
 *
 * The rules that keep this safe, in order of how much money they save:
 *   1. Processing stops the chain. The primary accepted the order; buying it
 *      again from the secondary is a double load, full stop.
 *   2. A permanent failure (bad number, bundle withdrawn, no provider code)
 *      stops the chain. It is not a provider problem, so the secondary would
 *      only be shopped a genuinely bad order.
 *   3. Only an explicitly failoverable failure (outage, empty float, this
 *      account's auth) tries the next provider. A soft "no" with no
 *      failoverable flag is treated as final, because an ambiguous no might
 *      be an accepted order wearing a failure costume.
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

                if ($result['state'] !== DeliveryState::Failed) {
                    /* Delivered or accepted-and-processing. Either way this
                       provider owns the order now; nobody else may buy it. */
                    return $result;
                }

                $last = $result;

                if (! $result['failoverable']) {
                    return $result;
                }

                Log::warning('Provider failed over', [
                    'provider' => $provider->name(),
                    'order' => $order->reference,
                    'error' => $result['message'] ?? null,
                ]);
            } catch (DeliveryException $e) {
                if (! $e->failoverable) {
                    throw $e;   /* Permanent or ambiguous. Do not shop it around. */
                }

                Log::warning('Provider unavailable, failing over', [
                    'provider' => $provider->name(),
                    'order' => $order->reference,
                    'error' => $e->getMessage(),
                ]);

                $last = [
                    'state' => DeliveryState::Failed,
                    'success' => false,
                    'reference' => null,
                    'message' => $e->getMessage(),
                    'provider' => $provider->key(),
                    'permanent' => false,
                    'failoverable' => true,
                ];
            }
        }

        return $last ?? [
            'state' => DeliveryState::Failed,
            'success' => false,
            'reference' => null,
            'message' => 'All providers failed.',
            'provider' => $this->key(),
            'permanent' => false,
            'failoverable' => true,
        ];
    }

    /**
     * Polling goes to the provider that accepted the order (stored on the row),
     * never to whichever provider happens to be first today.
     */
    public function checkStatus(Order $order): array
    {
        foreach ($this->providers as $provider) {
            if ($provider->key() === $order->delivery_provider) {
                return $provider->checkStatus($order);
            }
        }

        /* Unknown owner (e.g. accepted before this column existed). Ask the
           primary; its reference mapping is the best guess available. */
        return $this->providers[0]->checkStatus($order);
    }

    public function key(): string
    {
        return 'failover';
    }

    public function name(): string
    {
        return 'failover';
    }
}
