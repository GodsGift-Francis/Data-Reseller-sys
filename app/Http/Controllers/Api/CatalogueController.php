<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProductResource;
use App\Models\Network;
use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Cache;

class CatalogueController extends Controller
{
    /**
     * The catalogue changes a few times a month and is read on every visit, every
     * USSD session and every WhatsApp enquiry. Cache it. Busted by ProductObserver.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $networkCode = $request->string('network')->toString();

        $products = Cache::remember(
            'catalogue:' . ($networkCode ?: 'all'),
            now()->addHour(),
            fn () => Product::query()
                ->with('network')
                ->active()
                ->when($networkCode, fn ($q) => $q->whereHas(
                    'network',
                    fn ($n) => $n->where('code', $networkCode)
                ))
                ->orderBy('network_id')
                ->orderBy('volume_mb')
                ->get(),
        );

        return ProductResource::collection($products);
    }

    public function networks(): array
    {
        return [
            'data' => Network::active()
                ->orderBy('sort_order')
                ->get(['code', 'name', 'brand_color'])
                ->toArray(),
        ];
    }
}
