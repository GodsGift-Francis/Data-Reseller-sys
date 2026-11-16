<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Product;
use App\Services\PaymentService;
use App\Services\Providers\KorbaApiClient;
use App\Services\Providers\DataSiteBuilderApiClient;
use App\Services\SettingsService;
use Illuminate\Console\Command;

class CheckIntegrations extends Command
{
    protected $signature = 'integrations:check {--json : Output configuration findings as JSON}';

    protected $description = 'Inspect local payment/delivery configuration without calling providers or printing secrets.';

    public function handle(SettingsService $settings, PaymentService $payments, KorbaApiClient $korba, DataSiteBuilderApiClient $dataSiteBuilder): int
    {
        $driver = (string) $settings->get('delivery.driver', 'mock');
        $endpoint = (string) $settings->get('delivery.endpoint', '');
        $auth = (string) $settings->get('delivery.auth_type', 'bearer');
        $url = parse_url((string) config('app.url'));
        $publicHttps = ($url['scheme'] ?? '') === 'https'
            && ! in_array(strtolower($url['host'] ?? ''), ['', 'localhost', '127.0.0.1', '::1'], true);
        $products = Product::active()->whereHas('network', fn ($query) => $query->active())->get();
        $unmapped = $products->filter(fn ($product) => blank($product->provider_code))->count();
        $uncosted = $products->filter(fn ($product) => $product->base_price_pesewas <= 0)->count();
        $belowFeeMargin = $products->filter(fn ($product) => intdiv(((int) $product->selling_price_pesewas) * 9805, 10000) <= (int) $product->base_price_pesewas)->count();
        $korbaSelected = $driver === 'korba';
        $dataSiteBuilderSelected = $driver === 'datasitebuilder';
        $korbaConfigured = $korba->isConfigured();
        $dataSiteBuilderConfigured = $dataSiteBuilder->isConfigured();
        $deliveryUrlCheck = match ($driver) {
            'korba' => ['configured' => $korbaConfigured, 'detail' => 'Korba callback is checked for public HTTPS; URL is intentionally not printed.'],
            'datasitebuilder' => ['configured' => $publicHttps, 'detail' => 'Data Site Builder uses authenticated status polling and requires a public HTTPS callback base URL.'],
            'http' => ['configured' => parse_url($endpoint, PHP_URL_SCHEME) === 'https', 'detail' => 'Generic provider requires a supplier-confirmed HTTPS endpoint. URL is intentionally not printed.'],
            default => ['configured' => true, 'detail' => 'Not applicable until a supported delivery driver is selected; the delivery-driver check keeps checkout closed.'],
        };
        $deliveryCredentialsCheck = match ($driver) {
            'korba' => ['configured' => $korbaConfigured, 'detail' => 'Korba HMAC credential presence only; account access is not verified.'],
            'datasitebuilder' => ['configured' => $dataSiteBuilderConfigured, 'detail' => 'Supplier key presence and test/live prefix only; key validity is not tested.'],
            'http' => ['configured' => in_array($auth, ['bearer', 'api_key'], true) && filled($settings->get('delivery.auth_token')), 'detail' => 'Checks credentials for the generic HTTP adapter only.'],
            default => ['configured' => true, 'detail' => 'Not applicable until a supported delivery driver is selected; the delivery-driver check keeps checkout closed.'],
        };
        $paymentModeMatches = match ($driver) {
            'korba' => $payments->matchesKorbaEnvironment($korba->environment()),
            'datasitebuilder' => $payments->matchesDataSiteBuilderEnvironment($dataSiteBuilder->environment()),
            default => true,
        };
        $checks = [
            ['check' => 'Payment credentials', 'configured' => $payments->isConfigured(), 'detail' => $payments->isConfigured() ? 'Present; validity and account approval not tested.' : 'Paystack secret is missing.'],
            ['check' => 'Delivery driver', 'configured' => ($korbaSelected && $korbaConfigured) || ($dataSiteBuilderSelected && $dataSiteBuilderConfigured), 'detail' => $korbaSelected ? ($korbaConfigured ? 'Korba credentials and public callback are present; account access is not verified.' : 'Korba is selected but its environment, credentials or public HTTPS callback are incomplete.') : ($dataSiteBuilderSelected ? ($dataSiteBuilderConfigured ? 'A matching supplier key is present; account access is not verified.' : 'Data Site Builder is selected but its test/live key is missing or does not match the selected environment.') : ($driver === 'http' ? 'Generic HTTP selected; provider contract still requires validation.' : 'Mock/failover is not cleared for launch.'))],
            ['check' => 'Payment and supplier modes', 'configured' => $paymentModeMatches, 'detail' => in_array($driver, ['korba', 'datasitebuilder'], true) ? ($paymentModeMatches ? 'Paystack key prefix matches the selected supplier environment.' : 'Supplier sandbox requires a Paystack test key; supplier live mode requires a Paystack live key.') : 'Not applicable until a verified supplier is selected.'],
            ['check' => 'Delivery URL', 'configured' => $deliveryUrlCheck['configured'], 'detail' => $deliveryUrlCheck['detail']],
            ['check' => 'Delivery credentials', 'configured' => $deliveryCredentialsCheck['configured'], 'detail' => $deliveryCredentialsCheck['detail']],
            ['check' => 'Korba account configuration', 'configured' => ! $korbaSelected || $korbaConfigured, 'detail' => ! $korbaSelected ? 'Not selected.' : ($korbaConfigured ? 'Environment, numeric client ID, HMAC keys and public callback are present.' : 'Complete the owner-only Korba settings. No provider calls were made.')],
            ['check' => 'Public callback base URL', 'configured' => $publicHttps, 'detail' => 'Requires public HTTPS; reachability and callback authentication are not tested.'],
            ['check' => 'Active catalog', 'configured' => $products->isNotEmpty(), 'detail' => $products->count() . ' active bundles on active networks.'],
            ['check' => 'Provider SKU mapping', 'configured' => $products->isNotEmpty() && $unmapped === 0, 'detail' => $unmapped . ' active bundles have no supplier code.'],
            ['check' => 'Supplier costs', 'configured' => $products->isNotEmpty() && $uncosted === 0, 'detail' => $uncosted . ' active bundles have zero/unset cost; confirm actual wholesale costs.'],
            ['check' => 'Fee-aware margin', 'configured' => $products->isNotEmpty() && $belowFeeMargin === 0, 'detail' => $belowFeeMargin . ' active bundles fail the current 1.95% Ghana Paystack fee check. Confirm the merchant-specific rate before launch.'],
        ];
        $complete = collect($checks)->every(fn ($check) => $check['configured']);
        $manualGates = [
            'Verify supplier authority, account approval, resale terms, catalog, prices and prefunding requirements.',
            'Prove supplier-specific final-status confirmation through authenticated callbacks or verified polling.',
            'Prove duplicate protection and resolve unknown submissions before retrying, refunding or switching suppliers.',
            'Send supplier cost/quoted amount where required; never substitute our retail selling price.',
            'Prove settlement, margin after fees, queue/scheduler operation and one controlled delivery before live launch.',
        ];
        if ($this->option('json')) {
            $this->line(json_encode(['configuration_complete' => $complete, 'production_ready' => false, 'checks' => $checks, 'manual_gates' => $manualGates], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->table(['Check', 'Configured', 'Detail'], array_map(fn ($check) => [$check['check'], $check['configured'] ? 'YES' : 'NO', $check['detail']], $checks));
            $this->warn('Configuration inspection only: no network calls, purchases or credential validation. This is not launch approval.');
            foreach ($manualGates as $gate) {
                $this->line('- ' . $gate);
            }
        }

        return $complete ? self::SUCCESS : self::FAILURE;
    }
}
