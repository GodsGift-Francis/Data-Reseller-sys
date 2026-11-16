<?php

declare(strict_types=1);

namespace App\Services\Providers;

use App\Contracts\DataProvider;
use App\Exceptions\DeliveryException;
use App\Models\Order;
use App\Services\MsisdnService;

/** Korba bundle submission; an accepted response is never treated as delivery. */
class KorbaDataProvider implements DataProvider
{
    private const NETWORKS = [
        'mtn' => ['path' => 'mtn_data_topup/', 'field' => 'product_id'],
        'mtn_fibre' => ['path' => 'mtn_fibre_topup/', 'field' => 'product_id'],
        'airteltigo' => ['path' => 'airteltigo_data_topup/', 'field' => 'product_id'],
        'telecel' => ['path' => 'vodafone_data_topup/', 'field' => 'bundle_id'],
        'glo' => ['path' => 'new_glo_data_purchase/', 'field' => 'bundle_id'],
    ];

    public function __construct(
        private readonly KorbaApiClient $korba,
        private readonly MsisdnService $numbers,
    ) {}

    public static function supportsNetwork(string $network): bool
    {
        return isset(self::NETWORKS[$network]);
    }

    public function deliver(Order $order): array
    {
        $order->loadMissing('product.network');
        $network = self::NETWORKS[$order->product->network->code] ?? null;

        if ($network === null) {
            throw new DeliveryException('Korba does not support this network mapping.', permanent: true);
        }

        $recipient = $this->numbers->normalise($order->recipient_msisdn);
        $localNumber = $recipient !== '' ? $this->numbers->toLocal($recipient) : '';
        $productCode = trim((string) $order->product->provider_code);
        $cost = (int) $order->base_price_pesewas;

        if (! preg_match('/^0\d{9}$/', $localNumber)
            || $productCode === ''
            || $cost <= 0
            || ! preg_match('/^[A-Za-z0-9_-]{1,100}$/', $order->reference)) {
            throw new DeliveryException('Korba requires a valid local number, mapped product, positive supplier cost, and stable reference.', permanent: true);
        }

        if (! $this->korba->isConfigured()) {
            throw new DeliveryException('Korba credentials, environment, or public HTTPS callback are not configured.', permanent: true);
        }

        // Korba says identifiers and prices may change, and that the matching
        // lookup amount must be used on purchase. Fail closed when its current
        // catalog cannot prove this exact local mapping and cost snapshot.
        try {
            $catalog = $this->korba->lookupBundles($order->product->network->code);
        } catch (\Throwable) {
            throw new DeliveryException('Korba catalog could not be checked; no purchase was submitted.', safeToRetry: true);
        }

        $catalogBody = $catalog['body'] ?? null;
        if ($catalog['http_status'] < 200 || $catalog['http_status'] >= 300 || ! is_array($catalogBody)) {
            throw new DeliveryException('Korba catalog is unavailable; no purchase was submitted.', safeToRetry: true);
        }
        if (array_key_exists('success', $catalogBody) && $catalogBody['success'] !== true) {
            throw new DeliveryException('Korba catalog lookup was not successful; no purchase was submitted.', safeToRetry: true);
        }

        $currentAmount = $this->currentCatalogAmount($catalogBody, $network['field'], $productCode);
        if ($currentAmount === null) {
            throw new DeliveryException('Korba did not return one unambiguous current match for this bundle. No purchase was submitted.', permanent: true);
        }

        $currentCost = KorbaApiClient::amountPesewas($currentAmount);
        if ($currentCost === false || $currentCost !== $cost) {
            throw new DeliveryException('Korba bundle cost changed or is invalid. No purchase was submitted; review the catalog and order price.', permanent: true);
        }

        $payload = [
            'client_id' => $this->korba->clientId(),
            'customer_number' => $localNumber,
            'amount' => $currentAmount,
            'transaction_id' => $order->reference,
            'callback_url' => $this->korba->callbackUrl(),
            $network['field'] => $productCode,
        ];

        $response = $this->korba->post($network['path'], $payload);
        $body = $response['body'] ?? [];

        if (($response['http_status'] >= 200 && $response['http_status'] < 300)
            && (($body['success'] ?? false) === true)) {
            return [
                'state' => 'accepted',
                'success' => false,
                'reference' => $order->reference,
                'message' => 'Korba accepted the request; delivery status is being checked.',
                'provider' => $this->name(),
            ];
        }

        // Korba returns error_code 405 for a duplicate transaction ID. That can
        // mean a previous timed-out request already exists; reconcile, never resend.
        if ((string) ($body['error_code'] ?? '') === '405') {
            return [
                'state' => 'accepted',
                'success' => false,
                'reference' => $order->reference,
                'message' => 'Korba recognized this transaction ID; checking its existing status.',
                'provider' => $this->name(),
            ];
        }

        // The API docs do not define all failure codes as proof of non-acceptance.
        return [
            'state' => 'unknown',
            'success' => false,
            'reference' => $order->reference,
            'message' => 'Korba did not confirm the outcome; reconcile before retrying or refunding.',
            'provider' => $this->name(),
        ];
    }

    public function name(): string
    {
        return 'korba';
    }

    /**
     * The public docs require the current lookup amount but do not specify its
     * response envelope. Accept only one row carrying the documented identifier
     * and amount fields; unknown shapes stop before any purchase request.
     */
    private function currentCatalogAmount(array $body, string $identifierField, string $productCode): ?string
    {
        $matches = [];
        $walk = function (array $node) use (&$walk, &$matches, $identifierField, $productCode): void {
            if (isset($node[$identifierField]) && is_scalar($node[$identifierField])
                && hash_equals($productCode, (string) $node[$identifierField])) {
                $matches[] = $node;
            }

            foreach ($node as $value) {
                if (is_array($value)) {
                    $walk($value);
                }
            }
        };
        $walk($body);

        if (count($matches) !== 1 || ! array_key_exists('amount', $matches[0])) {
            return null;
        }

        $amount = $matches[0]['amount'];
        if (is_float($amount)) {
            $amount = number_format($amount, 2, '.', '');
        }
        if (! is_string($amount) && ! is_int($amount)) {
            return null;
        }

        $pesewas = KorbaApiClient::amountPesewas($amount);
        if ($pesewas === false || $pesewas <= 0) {
            return null;
        }

        return intdiv($pesewas, 100).'.'.str_pad((string) ($pesewas % 100), 2, '0', STR_PAD_LEFT);
    }
}
