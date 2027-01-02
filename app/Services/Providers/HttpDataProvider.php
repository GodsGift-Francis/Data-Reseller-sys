<?php

declare(strict_types=1);

namespace App\Services\Providers;

use App\Contracts\DataProvider;
use App\Enums\DeliveryState;
use App\Exceptions\DeliveryException;
use App\Models\Order;
use App\Services\MsisdnService;
use App\Services\SettingsService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * A configuration-driven provider, because Ghana's data reseller APIs are all the
 * same shape wearing different clothes: POST a number, a bundle code and maybe an
 * amount to an endpoint, with a bearer token or an API-key header, and read a
 * status back.
 *
 * Everything comes from Settings, so signing a new supplier is a form, not a code
 * change. The settings live under a prefix (default "delivery"), which is what lets
 * a second, fallback provider exist under "delivery.secondary" using this same code.
 *
 * Field mapping (Settings > Delivery), each key relative to the prefix:
 *   endpoint          https://api.reseller.com/v1/data
 *   auth_type         bearer | api_key | none
 *   auth_token        the secret (stored encrypted)
 *   auth_header       X-API-Key    (api_key only)
 *   field_msisdn      recipient
 *   field_bundle      plan_code    (value: product.provider_code)
 *   field_network     networkKey   (blank omits; value: product.provider_network,
 *                                   else network_map[network code])
 *   network_map       {"mtn":"YELLO","telecel":"TELECEL","airteltigo":"AT_PREMIUM"}
 *   send_amount       bool; false omits the amount entirely (DataHub/HashCommerceGH
 *                     document no amount field — sending a selling price they never
 *                     asked for is at best noise, at worst a validation error)
 *   field_amount      amount       (blank also omits)
 *   amount_source     selling | cost
 *   amount_unit       pesewas | cedis
 *   field_reference   reference    (blank omits; always send it if the API allows —
 *                                   it is the idempotency key that makes retries safe)
 *   number_format     local | e164
 *   status_path       data.status  (dot path; blank falls back to success_path)
 *   delivered_values  delivered,completed,success   (CSV, case-insensitive)
 *   processing_values processing,pending,accepted,queued
 *   failed_values     failed,refunded,rejected,error
 *   success_path      status       (legacy single-value mapping, still honoured)
 *   success_value     success
 *   reference_path    data.reference (dot path, optional)
 *   status_endpoint   https://api.reseller.com/v1/order-status (polling; may contain
 *                     {reference} / {order_reference} placeholders, otherwise the
 *                     provider reference is sent as ?{status_reference_param}=)
 *   status_reference_param  reference
 *
 * Async rule: a processing value means the provider ACCEPTED the order. It is
 * returned as DeliveryState::Processing, never as failure, so nothing retries or
 * fails over and loads the bundle a second time. Final state arrives by webhook
 * or by checkStatus() polling.
 */
class HttpDataProvider implements DataProvider
{
    public function __construct(
        private readonly SettingsService $settings,
        private readonly MsisdnService $msisdns,
        private readonly string $prefix = 'delivery',
    ) {}

    /** Read a setting under this provider's prefix. */
    private function conf(string $key, mixed $default = null): mixed
    {
        return $this->settings->get($this->prefix.'.'.$key, $default);
    }

    public function key(): string
    {
        return $this->prefix;
    }

    /**
     * The request this provider would send for an order. Public so the delivery:test
     * harness can show it in dry mode without spending a bundle.
     *
     * @return array{endpoint: string, payload: array<string, mixed>, headers: array<string, string>}
     */
    public function buildRequest(Order $order): array
    {
        $product = $order->product;

        $payload = [];

        $this->put($payload, (string) $this->conf('field_msisdn', 'recipient'), $this->formatNumber($order->recipient_msisdn));
        $this->put($payload, (string) $this->conf('field_bundle', 'plan'), $product->provider_code);

        $fieldNetwork = trim((string) $this->conf('field_network', ''));

        if ($fieldNetwork !== '') {
            $this->put($payload, $fieldNetwork, $this->networkValue($order));
        }

        if ($this->sendAmount()) {
            $amount = $this->conf('amount_source', 'selling') === 'cost'
                ? (int) $order->base_price_pesewas
                : (int) $order->selling_price_pesewas;

            if ($this->conf('amount_unit', 'pesewas') === 'cedis') {
                $amount = $amount / 100;
            }

            $this->put($payload, (string) $this->conf('field_amount', 'amount'), $amount);
        }

        $this->put($payload, (string) $this->conf('field_reference', 'reference'), $order->reference);

        $headers = match ($this->conf('auth_type', 'bearer')) {
            'bearer' => ['Authorization' => 'Bearer '.$this->maskFor()],
            'api_key' => [(string) $this->conf('auth_header', 'X-API-Key') => $this->maskFor()],
            default => [],
        };

        return [
            'endpoint' => (string) $this->conf('endpoint', ''),
            'payload' => $payload,
            'headers' => $headers,
        ];
    }

    public function deliver(Order $order): array
    {
        $order->loadMissing('product.network');

        $endpoint = (string) $this->conf('endpoint', '');

        if ($endpoint === '') {
            throw new DeliveryException('No delivery endpoint configured for '.$this->prefix.'.', permanent: true);
        }

        if (blank($order->product->provider_code)) {
            /* The bundle exists in our catalogue but has no upstream code, so the
               provider cannot possibly know what to send. Retrying will not help,
               and neither will the secondary: it needs a code too. */
            throw new DeliveryException(
                "Bundle {$order->product->sku} has no provider code set.",
                permanent: true,
            );
        }

        if (trim((string) $this->conf('field_network', '')) !== '' && $this->networkValue($order) === null) {
            throw new DeliveryException(
                "No provider network value for {$order->product->sku}: set provider_network on the bundle or network_map in Settings > Delivery.",
                permanent: true,
            );
        }

        $request = $this->buildRequest($order);

        try {
            /* No automatic HTTP retry on the purchase POST: if the first attempt
               reached the provider and the response was lost, a blind retry is a
               second purchase at any provider whose duplicate guard is weak. The
               reference field is the idempotency key; the job-level retry and the
               poller are the safe recovery paths. */
            $response = $this->client()->post($endpoint, $request['payload']);
        } catch (ConnectionException $e) {
            throw new DeliveryException('Provider unreachable: '.$e->getMessage(), failoverable: true);
        }

        return $this->interpret($order, $response, 'Delivery attempt');
    }

    public function checkStatus(Order $order): array
    {
        $endpoint = trim((string) $this->conf('status_endpoint', ''));

        if ($endpoint === '') {
            /* Webhook-only provider. Stay processing; the webhook or the poll
               timeout resolves the order. Never guess delivered. */
            return $this->result(DeliveryState::Processing, $order->provider_reference, 'No status endpoint configured; awaiting webhook.');
        }

        $url = str_replace(
            ['{reference}', '{order_reference}'],
            [urlencode((string) ($order->provider_reference ?: $order->reference)), urlencode($order->reference)],
            $endpoint,
        );

        $query = [];

        if ($url === $endpoint) {
            $param = trim((string) $this->conf('status_reference_param', 'reference')) ?: 'reference';
            $query[$param] = $order->provider_reference ?: $order->reference;
        }

        try {
            $response = $this->client()->get($url, $query);
        } catch (ConnectionException $e) {
            throw new DeliveryException('Provider status check unreachable: '.$e->getMessage(), failoverable: false);
        }

        if ($response->failed()) {
            /* A failed status check says nothing about the bundle. It is never a
               delivery failure and must never trigger a refund by itself; the
               poller backs off and the timeout is the backstop. */
            throw new DeliveryException(
                'Provider status check failed: HTTP '.$response->status(),
                failoverable: false,
            );
        }

        return $this->interpret($order, $response, 'Delivery status check', polling: true);
    }

    public function name(): string
    {
        return (string) ($this->conf('provider_name') ?: $this->prefix);
    }

    /**
     * Map one provider response onto a DeliveryState.
     *
     * @return array{state: DeliveryState, success: bool, reference: ?string, message: ?string, provider: string, permanent: bool, failoverable: bool}
     */
    private function interpret(Order $order, Response $response, string $logLabel, bool $polling = false): array
    {
        $body = $response->json() ?? [];

        Log::info($logLabel, [
            'provider' => $this->prefix,
            'order' => $order->reference,
            'status' => $response->status(),
            'body' => $body,
        ]);

        $reference = Arr::get($body, (string) $this->conf('reference_path', 'reference'));
        $reference = is_scalar($reference) && (string) $reference !== '' ? (string) $reference : $order->provider_reference;

        if ($response->status() === 409 && ! $polling) {
            /* Duplicate/processing guard: the provider already has this order.
               Accepted is accepted — poll for the outcome, do not buy again. */
            return $this->result(DeliveryState::Processing, $reference, 'Provider reports this order already exists/processing (HTTP 409).');
        }

        if ($response->failed()) {
            throw $this->classifyHttpFailure($response);
        }

        $state = $this->stateFromBody($body);

        return match ($state) {
            DeliveryState::Delivered => $this->result($state, $reference, null),
            DeliveryState::Processing => $this->result($state, $reference, 'Provider accepted; awaiting final confirmation.'),
            DeliveryState::Failed => $this->result(
                $state,
                $reference,
                'Provider reported failure: '.json_encode($body),
                permanent: ! $this->looksLikeFloatProblem($response->body()),
                failoverable: $this->looksLikeFloatProblem($response->body()),
            ),
        };
    }

    /**
     * HTTP failure taxonomy. The distinctions that cost money if wrong:
     *  - empty float (402, or a 4xx body saying insufficient balance) must fail
     *    over to the secondary, not refund while the secondary has float;
     *  - a genuinely bad order (400/404/422 validation) must NOT fail over;
     *  - auth/config failures (401/403) are this account's problem, so the
     *    secondary gets its chance, then the job retry/refund path runs;
     *  - 429/5xx are outages: fail over, else retry.
     */
    private function classifyHttpFailure(Response $response): DeliveryException
    {
        $status = $response->status();
        $detail = 'Provider HTTP '.$status.': '.$response->body();

        if ($status === 402 || $this->looksLikeFloatProblem($response->body())) {
            return new DeliveryException('Provider float/balance insufficient. '.$detail, failoverable: true);
        }

        if ($status === 429 || $status >= 500) {
            return new DeliveryException('Provider unavailable. '.$detail, failoverable: true);
        }

        if ($status === 401 || $status === 403) {
            return new DeliveryException('Provider auth/config rejected. '.$detail, failoverable: true);
        }

        /* Remaining 4xx: the upstream understood us and said no about THIS order. */
        return new DeliveryException('Provider rejected the order: '.$response->body(), permanent: true);
    }

    private function looksLikeFloatProblem(string $body): bool
    {
        return (bool) preg_match(
            '/insufficient|low balance|balance (is )?too low|not enough (balance|funds|float)|wallet.*(empty|insufficient)|float.*(empty|insufficient|exhausted)|out of float/i',
            $body,
        );
    }

    /** @param array<string, mixed> $body */
    private function stateFromBody(array $body): DeliveryState
    {
        $statusPath = trim((string) $this->conf('status_path', ''));
        $path = $statusPath !== '' ? $statusPath : (string) $this->conf('success_path', 'status');
        $actual = Arr::get($body, $path);

        if (is_bool($actual)) {
            /* Legacy boolean mapping (e.g. success=true). But a boolean accept
               flag beside a processing status is exactly DataHub's shape, so if
               a separate status path is configured it wins — handled above by
               preferring status_path. Here the boolean IS the status. */
            return $actual ? DeliveryState::Delivered : DeliveryState::Failed;
        }

        $value = strtolower(trim((string) $actual));

        if ($value === '') {
            /* No status at all on a 2xx. Legacy providers meant delivered; but
               if a status path was configured and came back empty, we simply
               do not know yet — processing and let polling/webhook decide. */
            return $statusPath !== '' ? DeliveryState::Processing : DeliveryState::Delivered;
        }

        if (in_array($value, $this->valueList('processing_values', 'processing,pending,accepted,queued,in_progress,inprogress'), true)) {
            return DeliveryState::Processing;
        }

        if (in_array($value, $this->valueList('failed_values', 'failed,failure,refunded,rejected,error,declined,cancelled,canceled'), true)) {
            return DeliveryState::Failed;
        }

        $delivered = $this->valueList('delivered_values', 'delivered,completed,complete,success,successful,sent,done');

        /* The legacy single success value always counts as delivered. */
        $legacy = strtolower(trim((string) $this->conf('success_value', 'success')));

        if ($legacy !== '') {
            $delivered[] = $legacy;
        }

        if (in_array($value, $delivered, true)) {
            return DeliveryState::Delivered;
        }

        /* Unknown status string. Never guess delivered (customer told a lie) and
           never guess failed (refund + possible double load). Processing is the
           only safe answer; polling/webhook/timeout resolves it. */
        Log::warning('Unknown provider delivery status; treating as processing', [
            'provider' => $this->prefix,
            'status_value' => $value,
        ]);

        return DeliveryState::Processing;
    }

    /** @return array<int, string> */
    private function valueList(string $key, string $default): array
    {
        $raw = (string) $this->conf($key, $default);

        return array_values(array_filter(array_map(
            fn (string $v): string => strtolower(trim($v)),
            explode(',', $raw),
        )));
    }

    /**
     * @return array{state: DeliveryState, success: bool, reference: ?string, message: ?string, provider: string, permanent: bool, failoverable: bool}
     */
    private function result(
        DeliveryState $state,
        ?string $reference,
        ?string $message,
        bool $permanent = false,
        bool $failoverable = false,
    ): array {
        return [
            'state' => $state,
            'success' => $state === DeliveryState::Delivered,
            'reference' => $reference,
            'message' => $message,
            'provider' => $this->prefix,
            'permanent' => $permanent,
            'failoverable' => $failoverable && ! $permanent,
        ];
    }

    private function client(): PendingRequest
    {
        $client = Http::acceptJson()->timeout(45);

        return match ($this->conf('auth_type', 'bearer')) {
            'bearer' => $client->withToken((string) $this->conf('auth_token')),
            'api_key' => $client->withHeaders([
                (string) $this->conf('auth_header', 'X-API-Key') => (string) $this->conf('auth_token'),
            ]),
            default => $client,
        };
    }

    private function sendAmount(): bool
    {
        $value = $this->conf('send_amount', true);

        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /** Per-product override wins; the Settings network map is the default. */
    private function networkValue(Order $order): ?string
    {
        $product = $order->product;

        if (filled($product->provider_network ?? null)) {
            return (string) $product->provider_network;
        }

        $map = $this->conf('network_map');

        if (is_string($map) && trim($map) !== '') {
            $decoded = json_decode($map, true);
            $map = is_array($decoded) ? $decoded : [];
        }

        if (! is_array($map)) {
            return null;
        }

        $code = $product->network->code;

        foreach ($map as $key => $value) {
            if (strcasecmp((string) $key, $code) === 0 && filled($value)) {
                return (string) $value;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $payload */
    private function put(array &$payload, string $field, mixed $value): void
    {
        $field = trim($field);

        if ($field === '' || $value === null || $value === '') {
            return;
        }

        $payload[$field] = $value;
    }

    private function maskFor(): string
    {
        $token = (string) $this->conf('auth_token');

        return $token === '' ? '(not set)' : str_repeat('*', 8).substr($token, -4);
    }

    /**
     * Most Ghanaian reseller APIs want the local 0244... form, a few want E.164.
     * We store E.164 because it is unambiguous, and convert at the boundary.
     */
    private function formatNumber(string $e164): string
    {
        return $this->conf('number_format', 'local') === 'e164'
            ? $e164
            : $this->msisdns->toLocal($e164);
    }
}
