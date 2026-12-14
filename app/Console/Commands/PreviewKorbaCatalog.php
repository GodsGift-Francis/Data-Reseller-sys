<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Providers\KorbaApiClient;
use Illuminate\Console\Command;
use Throwable;

class PreviewKorbaCatalog extends Command
{
    protected $signature = 'korba:catalog {network : mtn, mtn_fibre, airteltigo, telecel, or glo}';

    protected $description = 'Read a Korba sandbox bundle catalog for owner SKU mapping; this never submits a purchase.';

    public function handle(KorbaApiClient $korba): int
    {
        if ($korba->environment() !== 'sandbox') {
            $this->error('Catalog preview is limited to Korba sandbox. Select Sandbox in owner settings first.');

            return self::FAILURE;
        }

        if (! $korba->hasApiCredentials()) {
            $this->error('Configure Korba sandbox credentials in owner settings first. A public callback URL is not needed for a read-only catalog lookup.');

            return self::FAILURE;
        }

        try {
            $response = $korba->lookupBundles((string) $this->argument('network'));
        } catch (Throwable $e) {
            $this->error('Korba catalog lookup failed: '.$e->getMessage());

            return self::FAILURE;
        }

        if ($response['http_status'] < 200 || $response['http_status'] >= 300 || ! is_array($response['body'])) {
            $this->error('Korba did not return a successful JSON catalog response. HTTP '.$response['http_status'].'.');

            return self::FAILURE;
        }

        $this->line(json_encode($response['body'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $this->newLine();
        $this->comment('Map the exact Korba identifier and current GHS amount to the matching product. No purchase was submitted.');

        return self::SUCCESS;
    }
}
