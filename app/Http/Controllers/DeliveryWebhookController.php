<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\DeliveryState;
use App\Models\Order;
use App\Services\DeliveryResolutionService;
use App\Services\SettingsService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;

/**
 * Provider delivery webhooks: POST /webhooks/delivery/{primary|secondary}
 *
 * Signed or nothing. The endpoint only accepts events when a webhook secret is
 * configured for that provider in Settings > Delivery; an unsigned "delivered"
 * or "failed" from the internet must never resolve an order (a forged failure
 * would refund a delivered bundle, a forged success would strand a customer).
 *
 * Signature: HMAC-SHA256 of the raw body with the secret, hex, optionally
 * prefixed "sha256=", in the configured header (default X-Signature). Providers
 * with a different scheme keep using polling until their scheme is confirmed
 * from their docs — we do not guess signature formats with money attached.
 *
 * Payload mapping (Settings, per provider prefix):
 *   webhook_reference_path           our order reference (default reference)
 *   webhook_provider_reference_path  provider reference (default data.reference)
 *   webhook_status_path              status value (default status; falls back to
 *                                    status_path when unset)
 * Status values reuse delivered_values / processing_values / failed_values.
 */
class DeliveryWebhookController extends Controller
{
    public function __construct(
        private readonly SettingsService $settings,
        private readonly DeliveryResolutionService $resolution,
    ) {}

    public function handle(Request $request, string $provider = 'primary'): Response
    {
        $prefix = match ($provider) {
            'primary' => 'delivery',
            'secondary' => 'delivery.secondary',
            default => null,
        };

        if ($prefix === null) {
            return response('Unknown provider', 404);
        }

        $secret = (string) $this->settings->get($prefix.'.webhook_secret', '');

        if ($secret === '') {
            Log::warning('Delivery webhook received but no secret configured; rejecting', [
                'provider' => $prefix,
                'ip' => $request->ip(),
            ]);

            return response('Webhook not configured', 503);
        }

        $header = (string) $this->settings->get($prefix.'.webhook_signature_header', 'X-Signature');
        $signature = trim((string) $request->header($header, ''));

        if (str_starts_with(strtolower($signature), 'sha256=')) {
            $signature = substr($signature, 7);
        }

        $expected = hash_hmac('sha256', $request->getContent(), $secret);

        if ($signature === '' || ! hash_equals($expected, strtolower($signature))) {
            Log::warning('Rejected delivery webhook: bad signature', [
                'provider' => $prefix,
                'ip' => $request->ip(),
            ]);

            return response('Invalid signature', 401);
        }

        $body = $request->json()->all();

        $ourReference = Arr::get($body, (string) $this->settings->get($prefix.'.webhook_reference_path', 'reference'));
        $providerReference = Arr::get($body, (string) $this->settings->get($prefix.'.webhook_provider_reference_path', 'data.reference'));

        $order = null;

        if (is_scalar($ourReference) && (string) $ourReference !== '') {
            $order = Order::with(['product', 'customer'])->where('reference', (string) $ourReference)->first();
        }

        if ($order === null && is_scalar($providerReference) && (string) $providerReference !== '') {
            $order = Order::with(['product', 'customer'])
                ->where('provider_reference', (string) $providerReference)
                ->first();
        }

        if ($order === null) {
            Log::warning('Delivery webhook for unknown order', [
                'provider' => $prefix,
                'reference' => $ourReference,
                'provider_reference' => $providerReference,
            ]);

            return response('Unknown order', 200);   // 200, or the provider retries forever
        }

        /* An event from the secondary must not resolve an order the primary
           owns (and vice versa) once ownership is recorded. */
        if ($order->delivery_provider !== null && $order->delivery_provider !== $prefix) {
            Log::warning('Delivery webhook from non-owning provider ignored', [
                'order' => $order->reference,
                'owner' => $order->delivery_provider,
                'sender' => $prefix,
            ]);

            return response('Not the owning provider', 200);
        }

        $statusPath = (string) ($this->settings->get($prefix.'.webhook_status_path')
            ?: $this->settings->get($prefix.'.status_path')
            ?: 'status');

        $state = $this->stateFromValue(Arr::get($body, $statusPath), $prefix);

        if ($state === null) {
            /* Unknown status: acknowledge, change nothing, let polling decide. */
            Log::warning('Delivery webhook with unknown status ignored', [
                'order' => $order->reference,
                'status' => Arr::get($body, $statusPath),
            ]);

            return response('Unknown status', 200);
        }

        $this->resolution->resolve($order, [
            'state' => $state,
            'reference' => is_scalar($providerReference) ? (string) $providerReference : null,
            'message' => $state === DeliveryState::Failed
                ? 'Provider webhook reported failure: '.json_encode($body)
                : null,
            'provider' => $prefix,
            'permanent' => $state === DeliveryState::Failed,
        ]);

        return response('OK', 200);
    }

    private function stateFromValue(mixed $value, string $prefix): ?DeliveryState
    {
        if (is_bool($value)) {
            return $value ? DeliveryState::Delivered : DeliveryState::Failed;
        }

        $value = strtolower(trim((string) $value));

        if ($value === '') {
            return null;
        }

        $lists = [
            DeliveryState::Processing->value => $this->valueList($prefix, 'processing_values', 'processing,pending,accepted,queued,in_progress,inprogress'),
            DeliveryState::Failed->value => $this->valueList($prefix, 'failed_values', 'failed,failure,refunded,rejected,error,declined,cancelled,canceled'),
            DeliveryState::Delivered->value => $this->valueList($prefix, 'delivered_values', 'delivered,completed,complete,success,successful,sent,done'),
        ];

        foreach ($lists as $state => $values) {
            if (in_array($value, $values, true)) {
                return DeliveryState::from($state);
            }
        }

        return null;
    }

    /** @return array<int, string> */
    private function valueList(string $prefix, string $key, string $default): array
    {
        $raw = (string) $this->settings->get($prefix.'.'.$key, $default);

        return array_values(array_filter(array_map(
            fn (string $v): string => strtolower(trim($v)),
            explode(',', $raw),
        )));
    }
}
