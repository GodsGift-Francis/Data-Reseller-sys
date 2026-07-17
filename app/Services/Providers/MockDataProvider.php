<?php

declare(strict_types=1);

namespace App\Services\Providers;

use App\Contracts\DataProvider;
use App\Models\Order;
use Illuminate\Support\Str;

/**
 * Development and CI only. It never touches a network, so tests can exercise the
 * whole order lifecycle without spending a pesewa or depending on an upstream
 * being awake.
 */
class MockDataProvider implements DataProvider
{
    public function deliver(Order $order): array
    {
        return [
            'success' => true,
            'reference' => 'MOCK-' . Str::upper(Str::random(10)),
            'message' => 'Delivered by mock provider (no bundle was actually sent).',
        ];
    }

    public function name(): string
    {
        return 'mock';
    }
}
