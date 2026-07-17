<?php

declare(strict_types=1);

namespace App\Observers;

use App\Models\Network;
use App\Models\Product;
use Illuminate\Support\Facades\Cache;

/**
 * A price edit that does not show up on the site for an hour is a support ticket
 * and, if the price went up, a loss. Bust the catalogue cache on every write.
 */
class ProductObserver
{
    public function saved(Product $product): void
    {
        $this->flush();
    }

    public function deleted(Product $product): void
    {
        $this->flush();
    }

    private function flush(): void
    {
        Cache::forget('catalogue:all');

        foreach (Network::pluck('code') as $code) {
            Cache::forget('catalogue:' . $code);
        }
    }
}
