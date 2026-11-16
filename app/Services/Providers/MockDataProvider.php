<?php

declare(strict_types=1);

namespace App\Services\Providers;

use App\Contracts\DataProvider;
use App\Exceptions\DeliveryException;
use App\Models\Order;
use App\Services\SettingsService;
use Illuminate\Support\Str;

/**
 * Development, CI, and failure drills. It never touches a network.
 *
 * The outcome is driven by the setting delivery.mock_outcome so Sprint 4 can prove
 * the auto-refund and retry paths fire correctly before a real customer ever depends
 * on them:
 *   success          delivers cleanly (the default)
 *   fail_permanent   throws a permanent DeliveryException -> immediate auto-refund
 *   fail_transient   throws a retryable DeliveryException  -> retries then refunds
 *   soft_fail        returns success=false                 -> retries then refunds
 */
class MockDataProvider implements DataProvider
{
    public function __construct(private readonly SettingsService $settings) {}

    public function deliver(Order $order): array
    {
        return match ($this->settings->get('delivery.mock_outcome', 'success')) {
            'fail_permanent' => throw new DeliveryException('Drill: permanent failure.', permanent: true),
            'fail_transient' => throw new DeliveryException('Drill: not submitted, safe to retry.', safeToRetry: true),
            'soft_fail' => ['state' => 'retryable', 'success' => false, 'reference' => null, 'message' => 'Drill: purchase was not accepted.'],
            'accepted' => ['state' => 'accepted', 'success' => false, 'reference' => 'MOCK-PENDING-'.$order->reference, 'message' => 'Mock accepted; delivery is not confirmed.'],
            'unknown' => ['state' => 'unknown', 'success' => false, 'reference' => null, 'message' => 'Mock uncertain outcome; reconcile before retry.'],
            default => [
                'state' => 'delivered',
                'success' => true,
                'reference' => 'MOCK-'.Str::upper(Str::random(10)),
                'message' => 'Delivered by mock provider (no bundle was actually sent).',
            ],
        };
    }

    public function name(): string
    {
        return 'mock';
    }
}
