<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Contracts\DataProvider;
use App\Enums\DeliveryState;
use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Services\MsisdnService;
use App\Services\Providers\HttpDataProvider;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Prove delivery in isolation, with no payment involved. This is the tool for
 * Sprint 1 (get the field mapping right) and Sprint 4 (watch a failure auto-refund).
 *
 *   php artisan delivery:test MTN-1GB-30D 0244123456 --dry
 *       Shows the exact request the provider would send. Sends nothing.
 *
 *   php artisan delivery:test MTN-1GB-30D 0244123456 --live
 *       Actually calls the provider and loads a real bundle. Costs you one bundle.
 *
 * The order it creates is rolled back in dry mode and left as a real record in live
 * mode, so live runs show up in the admin exactly as a customer order would.
 */
class TestDelivery extends Command
{
    protected $signature = 'delivery:test {sku} {msisdn} {--dry} {--live}';

    protected $description = 'Fire the delivery provider directly, with no payment, to validate the upstream.';

    public function handle(DataProvider $provider): int
    {
        if (! $this->option('dry') && ! $this->option('live')) {
            $this->error('Pass --dry to preview the request, or --live to actually send a bundle.');

            return self::FAILURE;
        }

        $product = Product::with('network')->where('sku', $this->argument('sku'))->first();

        if (! $product) {
            $this->error('No product with SKU '.$this->argument('sku'));

            return self::FAILURE;
        }

        if (blank($product->provider_code)) {
            $this->warn('This bundle has no provider_code. Set it on Catalogue > Cost prices, or delivery will fail permanently.');
        }

        $this->line('Provider in use: <info>'.$provider->name().'</info>');

        if ($this->option('dry')) {
            return $this->dryRun($provider, $product);
        }

        return $this->liveRun($provider, $product);
    }

    private function dryRun(DataProvider $provider, Product $product): int
    {
        if (! $provider instanceof HttpDataProvider) {
            $this->warn('Dry run only previews the HTTP provider. Current driver is '.$provider->name().'.');

            return self::SUCCESS;
        }

        /* Build an unsaved order so nothing hits the database in a dry run. */
        $order = new Order([
            'reference' => 'DRYRUN-'.Str::upper(Str::random(6)),
            'recipient_msisdn' => $this->normalisedOrFail(),
            'selling_price_pesewas' => $product->selling_price_pesewas,
        ]);
        $order->setRelation('product', $product);

        $request = $provider->buildRequest($order);

        $this->newLine();
        $this->line('POST '.($request['endpoint'] ?: '(no endpoint configured)'));
        $this->line('Headers: '.json_encode($request['headers']));
        $this->line('Body:    '.json_encode($request['payload'], JSON_PRETTY_PRINT));
        $this->newLine();
        $this->info('Dry run only. Nothing was sent. If the mapping above is wrong, fix it in Settings > Delivery.');

        return self::SUCCESS;
    }

    private function liveRun(DataProvider $provider, Product $product): int
    {
        if (! $this->confirm('This will attempt a REAL delivery and may cost you one bundle. Continue?')) {
            return self::SUCCESS;
        }

        $msisdn = $this->normalisedOrFail();

        $order = DB::transaction(function () use ($product, $msisdn): Order {
            $customer = Customer::firstOrCreate(['msisdn' => $msisdn]);

            return Order::create([
                'reference' => 'TEST-'.Str::upper(Str::random(8)),
                'customer_id' => $customer->id,
                'product_id' => $product->id,
                'recipient_msisdn' => $msisdn,
                'status' => OrderStatus::Processing,
                'channel' => OrderChannel::Admin,
                'base_price_pesewas' => $product->base_price_pesewas,
                'selling_price_pesewas' => $product->selling_price_pesewas,
                'paid_at' => now(),
            ]);
        });

        try {
            $result = $provider->deliver($order->load('product.network'));
        } catch (Throwable $e) {
            $order->update(['status' => OrderStatus::Failed, 'failure_reason' => $e->getMessage()]);
            $this->error('Delivery threw: '.$e->getMessage());

            return self::FAILURE;
        }

        if ($result['state'] === DeliveryState::Processing) {
            $order->update([
                'status' => OrderStatus::Processing,
                'provider_reference' => $result['reference'] ?? null,
                'delivery_provider' => $result['provider'],
                'delivery_accepted_at' => now(),
            ]);
            $this->warn('Accepted by the provider, not yet confirmed. Provider reference: '.($result['reference'] ?: 'none'));
            $this->line('The poller/webhook will confirm it; watch the order in admin and check the phone.');

            return self::SUCCESS;
        }

        if ($result['state'] === DeliveryState::Delivered) {
            $order->update([
                'status' => OrderStatus::Delivered,
                'delivered_at' => now(),
                'provider_reference' => $result['reference'] ?? null,
                'delivery_provider' => $result['provider'],
            ]);
            $this->info('Delivered. Provider reference: '.($result['reference'] ?: 'none'));
            $this->line('Now check the phone. If the bundle landed, Sprint 1 is done.');

            return self::SUCCESS;
        }

        $order->update(['status' => OrderStatus::Failed, 'failure_reason' => $result['message'] ?? 'unknown']);
        $this->error('Provider reported failure: '.($result['message'] ?? 'unknown'));

        return self::FAILURE;
    }

    private function normalisedOrFail(): string
    {
        $msisdn = app(MsisdnService::class)->normalise($this->argument('msisdn'));

        if ($msisdn === '') {
            $this->error('That is not a valid Ghana number.');
            exit(self::FAILURE);
        }

        return $msisdn;
    }
}
