<?php

declare(strict_types=1);

use App\Contracts\DataProvider;
use App\Enums\DeliveryState;
use App\Exceptions\DeliveryException;
use App\Models\Order;
use App\Services\Providers\FailoverDataProvider;
use App\Services\Providers\MockDataProvider;
use App\Services\SettingsService;

/**
 * Sprint 4 and 7. The mock provider's drill modes and the failover chain both exist
 * to be depended on when something upstream breaks, so their behaviour is pinned here.
 */
it('mock provider delivers success by default', function () {
    $result = app(MockDataProvider::class)->deliver(new Order);

    expect($result['success'])->toBeTrue();
});

it('mock provider throws a permanent failure on the fail_permanent drill', function () {
    app(SettingsService::class)->set('delivery.mock_outcome', 'fail_permanent', 'delivery');

    try {
        app(MockDataProvider::class)->deliver(new Order);
        throw new RuntimeException('Expected a DeliveryException but none was thrown');
    } catch (DeliveryException $e) {
        expect($e->permanent)->toBeTrue();
    }
});

it('mock provider throws a transient failure on the fail_transient drill', function () {
    app(SettingsService::class)->set('delivery.mock_outcome', 'fail_transient', 'delivery');

    try {
        app(MockDataProvider::class)->deliver(new Order);
        throw new RuntimeException('Expected a DeliveryException but none was thrown');
    } catch (DeliveryException $e) {
        expect($e->permanent)->toBeFalse();
    }
});

it('failover tries the next provider when the first is unavailable', function () {
    $down = new class implements DataProvider
    {
        public function deliver(Order $order): array
        {
            throw new DeliveryException('down');   /* transient */
        }

        public function checkStatus(Order $order): array
        {
            return $this->deliver($order);
        }

        public function key(): string
        {
            return 'down';
        }

        public function name(): string
        {
            return 'down';
        }
    };

    $up = new class implements DataProvider
    {
        public function deliver(Order $order): array
        {
            return ['state' => DeliveryState::Delivered, 'success' => true, 'reference' => 'OK-1', 'message' => null, 'provider' => 'up', 'permanent' => false, 'failoverable' => false];
        }

        public function checkStatus(Order $order): array
        {
            return $this->deliver($order);
        }

        public function key(): string
        {
            return 'up';
        }

        public function name(): string
        {
            return 'up';
        }
    };

    $result = (new FailoverDataProvider([$down, $up]))->deliver(new Order);

    expect($result['success'])->toBeTrue()
        ->and($result['reference'])->toBe('OK-1');
});

it('failover does not shop a permanent failure around', function () {
    $counter = new stdClass;
    $counter->calls = 0;

    $permanent = new class implements DataProvider
    {
        public function deliver(Order $order): array
        {
            throw new DeliveryException('bad number', permanent: true);
        }

        public function checkStatus(Order $order): array
        {
            return $this->deliver($order);
        }

        public function key(): string
        {
            return 'primary';
        }

        public function name(): string
        {
            return 'primary';
        }
    };

    $secondary = new class($counter) implements DataProvider
    {
        public function __construct(private stdClass $counter) {}

        public function deliver(Order $order): array
        {
            $this->counter->calls++;

            return ['state' => DeliveryState::Delivered, 'success' => true, 'reference' => 'x', 'message' => null, 'provider' => 'secondary', 'permanent' => false, 'failoverable' => false];
        }

        public function checkStatus(Order $order): array
        {
            return $this->deliver($order);
        }

        public function key(): string
        {
            return 'secondary';
        }

        public function name(): string
        {
            return 'secondary';
        }
    };

    expect(fn () => (new FailoverDataProvider([$permanent, $secondary]))->deliver(new Order))
        ->toThrow(DeliveryException::class);

    /* Secondary must never see a permanently-bad order. */
    expect($counter->calls)->toBe(0);
});
