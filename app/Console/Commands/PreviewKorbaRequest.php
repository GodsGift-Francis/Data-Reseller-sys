<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Order;
use App\Models\Product;
use App\Services\Providers\KorbaSandboxClient;
use Illuminate\Console\Command;
use InvalidArgumentException;

class PreviewKorbaRequest extends Command
{
    protected $signature = 'korba:preview {sku} {recipient}';

    protected $description = 'Preview a Korba sandbox data request without contacting Korba or creating an order.';

    public function handle(KorbaSandboxClient $client): int
    {
        $product = Product::with('network')->where('sku', $this->argument('sku'))->first();
        if (! $product) {
            $this->error('Unknown product SKU.');

            return self::FAILURE;
        }
        $order = new Order(['reference' => 'PREVIEW-NOT-SENT', 'recipient_msisdn' => $this->argument('recipient'),
            'base_price_pesewas' => $product->base_price_pesewas]);
        $order->setRelation('product', $product);
        try {
            $this->line(json_encode($client->purchasePreview($order), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
