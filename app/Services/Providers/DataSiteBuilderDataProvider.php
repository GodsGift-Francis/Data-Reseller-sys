<?php

declare(strict_types=1);

namespace App\Services\Providers;

use App\Contracts\DataProvider;
use App\Exceptions\DeliveryException;
use App\Models\Order;
use App\Services\MsisdnService;

/** Data Site Builder Ghana bundle delivery. A pending/uncertain result is reconciled, never resubmitted. */
class DataSiteBuilderDataProvider implements DataProvider
{
    private const NETWORKS = ['mtn', 'telecel', 'airteltigo'];

    public function __construct(
        private readonly DataSiteBuilderApiClient $api,
        private readonly MsisdnService $numbers,
    ) {}

    public static function supportsNetwork(string $network): bool
    {
        return in_array($network, self::NETWORKS, true);
    }

    public function deliver(Order $order): array
    {
        $order->loadMissing('product.network');
        $network = (string) $order->product->network?->code;
        $code = trim((string) $order->product->provider_code);
        $recipient = $this->numbers->toLocal($this->numbers->normalise($order->recipient_msisdn));
        $volume = (int) $order->product->volume_mb;
        $cost = (int) $order->base_price_pesewas;

        if (! $this->api->isConfigured()) {
            throw new DeliveryException('Data Site Builder key does not match the selected test or live environment.', permanent: true);
        }
        if (! self::supportsNetwork($network)
            || ! preg_match('/^[a-f0-9]{24}$/i', $code)
            || ! preg_match('/^0\d{9}$/', $recipient)
            || $volume <= 0 || $cost <= 0
            || ! preg_match('/^[A-Za-z0-9_-]{1,100}$/', $order->reference)) {
            throw new DeliveryException('Data Site Builder requires a mapped bundle, valid Ghana number, positive supplier cost and stable order reference.', permanent: true);
        }

        try {
            $catalog = $this->api->catalog($network, $this->api->environment() === 'test' ? 'cheap' : null);
        } catch (\Throwable) {
            throw new DeliveryException('Supplier catalogue check failed; no purchase was submitted.', safeToRetry: true);
        }

        $body = $catalog['body'] ?? null;
        $bundles = is_array($body) ? ($body['data']['bundles'] ?? null) : null;
        if ($catalog['http_status'] < 200 || $catalog['http_status'] >= 300
            || ! is_array($bundles) || ($body['status'] ?? null) !== 'success') {
            throw new DeliveryException('Supplier catalogue is unavailable; no purchase was submitted.', safeToRetry: true);
        }

        $testMode = $this->api->environment() === 'test';
        $matches = array_values(array_filter($bundles, function ($bundle) use ($testMode, $code, $network, $volume): bool {
            if (! is_array($bundle)) {
                return false;
            }

            if (! $testMode) {
                return hash_equals($code, (string) ($bundle['id'] ?? ''));
            }

            $catalogVolume = (float) ($bundle['volume_mb'] ?? 0);

            return ($bundle['network'] ?? null) === $network
                && ($bundle['type'] ?? null) === 'cheap'
                && $catalogVolume > 0
                && abs(($catalogVolume / 1024) - ($volume / 1000)) <= 0.05;
        }));
        if (count($matches) !== 1) {
            throw new DeliveryException('Supplier catalogue has no unique match for this bundle. No purchase was submitted.', permanent: true);
        }

        $bundle = $matches[0];
        $currentCost = KorbaApiClient::amountPesewas($bundle['price'] ?? null);
        $providerVolume = (float) ($bundle['volume_mb'] ?? 0);
        $localGigabytes = $volume / 1000;
        $supplierGigabytes = $providerVolume / 1024;
        $purchaseCode = trim((string) ($bundle['id'] ?? ''));
        if (($bundle['network'] ?? null) !== $network
            || ! preg_match('/^[a-f0-9]{24}$/i', $purchaseCode)
            || $providerVolume <= 0
            || abs($supplierGigabytes - $localGigabytes) > 0.05
            || ($bundle['currency'] ?? 'GHS') !== 'GHS'
            || $currentCost === false || $currentCost <= 0
            || (! $testMode && $currentCost !== $cost)) {
            throw new DeliveryException('Supplier bundle or cost changed. No purchase was submitted; review the product and margin.', permanent: true);
        }

        try {
            $response = $this->api->buyData([
                'id' => $purchaseCode,
                'ref' => $order->reference,
                'phone' => $recipient,
                'volumeInMB' => $providerVolume,
                'networkType' => $network,
            ]);
        } catch (\Throwable) {
            return [
                'state' => 'unknown', 'success' => false, 'reference' => null,
                'message' => 'Supplier outcome is uncertain. Reconcile the client reference before any retry or refund.',
                'provider' => $this->name(),
            ];
        }

        $body = $response['body'] ?? [];
        $data = is_array($body) ? ($body['data'] ?? []) : [];
        $supplierReference = trim((string) ($data['reference'] ?? ''));
        $status = strtolower((string) ($data['status'] ?? ''));
        $httpStatus = (int) ($response['http_status'] ?? 0);
        $apiStatus = (string) ($body['status'] ?? '');
        $successfulResponse = $httpStatus >= 200 && $httpStatus < 300 && $apiStatus === 'success';
        $returnedAmount = $data['amount'] ?? null;
        $amountPesewas = $returnedAmount === null ? $cost : KorbaApiClient::amountPesewas($returnedAmount);

        if ($testMode && ($body['sandbox'] ?? $data['sandbox'] ?? false) !== true) {
            return ['state' => 'unknown', 'success' => false, 'reference' => $supplierReference ?: null,
                'message' => 'Sandbox mode was not confirmed in the supplier response. Reconcile before any retry or refund.', 'provider' => $this->name()];
        }

        if (! $testMode && ($amountPesewas === false || $amountPesewas !== $cost)) {
            return ['state' => 'unknown', 'success' => false, 'reference' => $supplierReference ?: null,
                'message' => 'Supplier response amount did not match the order cost. Reconcile before any refund.', 'provider' => $this->name()];
        }

        if ($successfulResponse && in_array($status, ['completed', 'success'], true)) {
            return ['state' => 'delivered', 'success' => true, 'reference' => $supplierReference ?: $order->reference,
                'message' => 'Supplier confirmed delivery.', 'provider' => $this->name()];
        }

        if ($successfulResponse && in_array($status, ['pending', 'waiting', 'processing'], true) && $supplierReference !== '') {
            return ['state' => 'accepted', 'success' => false, 'reference' => $supplierReference,
                'message' => 'Supplier accepted the order; delivery status is being checked.', 'provider' => $this->name()];
        }

        if ($apiStatus === 'error'
            && (($data['refunded'] ?? $body['refunded'] ?? false) === true || in_array($status, ['failed', 'refunded'], true))) {
            return ['state' => 'rejected', 'success' => false, 'reference' => $supplierReference ?: null,
                'message' => 'Supplier confirmed the order failed and its wallet refund.', 'provider' => $this->name()];
        }

        return ['state' => 'unknown', 'success' => false, 'reference' => $supplierReference ?: null,
            'message' => 'Supplier did not confirm a final outcome. Reconcile before any retry or refund.', 'provider' => $this->name()];
    }

    public function name(): string
    {
        return 'datasitebuilder';
    }
}
