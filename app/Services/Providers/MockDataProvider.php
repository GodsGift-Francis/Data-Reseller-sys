<?php

declare(strict_types=1);

namespace App\Services\Providers;

use App\Contracts\DataProvider;
use App\Enums\DeliveryState;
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
 *   success                  delivers cleanly (the default)
 *   fail_permanent           throws a permanent DeliveryException -> immediate auto-refund
 *   fail_transient           throws a retryable DeliveryException  -> retries then refunds
 *   soft_fail                returns state=failed, failoverable   -> retries then refunds
 *   processing_then_success  accepts (processing), poll/webhook confirms delivered
 *   processing_forever       accepts and never confirms -> poll timeout refunds
 */
class MockDataProvider implements DataProvider
{
    public function __construct(private readonly SettingsService $settings) {}

    public function deliver(Order $order): array
    {
        return match ($this->settings->get('delivery.mock_outcome', 'success')) {
            'fail_permanent' => throw new DeliveryException('Drill: permanent failure.', permanent: true),
            'fail_transient' => throw new DeliveryException('Drill: transient failure.'),
            'soft_fail' => $this->result(DeliveryState::Failed, null, 'Drill: provider said no.', failoverable: true),
            'processing_then_success', 'processing_forever' => $this->result(
                DeliveryState::Processing,
                'MOCK-'.Str::upper(Str::random(10)),
                'Drill: accepted, awaiting confirmation.',
            ),
            default => $this->result(
                DeliveryState::Delivered,
                'MOCK-'.Str::upper(Str::random(10)),
                'Delivered by mock provider (no bundle was actually sent).',
            ),
        };
    }

    public function checkStatus(Order $order): array
    {
        return match ($this->settings->get('delivery.mock_outcome', 'success')) {
            'processing_forever' => $this->result(DeliveryState::Processing, $order->provider_reference, 'Drill: still processing.'),
            default => $this->result(DeliveryState::Delivered, $order->provider_reference, 'Drill: confirmed delivered.'),
        };
    }

    public function key(): string
    {
        return 'mock';
    }

    public function name(): string
    {
        return 'mock';
    }

    /**
     * @return array{state: DeliveryState, success: bool, reference: ?string, message: ?string, provider: string, permanent: bool, failoverable: bool}
     */
    private function result(DeliveryState $state, ?string $reference, ?string $message, bool $failoverable = false): array
    {
        return [
            'state' => $state,
            'success' => $state === DeliveryState::Delivered,
            'reference' => $reference,
            'message' => $message,
            'provider' => $this->key(),
            'permanent' => false,
            'failoverable' => $failoverable,
        ];
    }
}
