<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Order;
use App\Services\SettingsService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

/**
 * Sprint 2. Paystack signs its webhooks, and our handler rightly rejects anything
 * unsigned. That makes the paid-to-delivered path awkward to test locally without a
 * public tunnel. This command signs a charge.success exactly as Paystack would and
 * posts it to our own endpoint, so the whole chain (verify signature, match amount,
 * mark paid, dispatch delivery) can be exercised on a laptop.
 *
 *   php artisan paystack:simulate SDG-ABC12345
 *
 * Test mode only. It refuses to run when Paystack is set to live keys.
 */
class SimulatePaystackWebhook extends Command
{
    protected $signature = 'paystack:simulate {reference} {--amount=}';

    protected $description = 'Post a correctly-signed test charge.success webhook to the local endpoint.';

    public function handle(SettingsService $settings): int
    {
        $secret = (string) ($settings->get('payments.paystack_secret') ?: config('services.paystack.secret'));

        if (str_starts_with($secret, 'sk_live_')) {
            $this->error('Refusing to simulate against a LIVE Paystack key. Use test keys.');

            return self::FAILURE;
        }

        $order = Order::where('reference', $this->argument('reference'))->first();

        if (! $order) {
            $this->error('No order with reference ' . $this->argument('reference'));

            return self::FAILURE;
        }

        $amount = (int) ($this->option('amount') ?? $order->selling_price_pesewas);

        $payload = json_encode([
            'event' => 'charge.success',
            'data' => [
                'reference' => $order->reference,
                'amount' => $amount,
                'status' => 'success',
            ],
        ]);

        $signature = hash_hmac('sha512', $payload, $secret);

        $response = Http::withHeaders([
            'Content-Type' => 'application/json',
            'x-paystack-signature' => $signature,
        ])->withBody($payload, 'application/json')
            ->post(route('webhooks.paystack'));

        $this->line('Endpoint responded: ' . $response->status() . ' ' . $response->body());
        $this->line('Order is now: <info>' . $order->fresh()->status->value . '</info>');

        return $response->successful() ? self::SUCCESS : self::FAILURE;
    }
}
