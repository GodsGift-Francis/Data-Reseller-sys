<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Providers\DataSiteBuilderApiClient;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

class PreviewDataSiteBuilderCatalog extends Command
{
    protected $signature = 'datasitebuilder:catalog {network? : mtn, mtn_xpress, telecel, or airteltigo} {type? : cheap or instant}';

    protected $description = 'Read the Data Site Builder bundle catalogue; this command never submits a purchase.';

    public function handle(DataSiteBuilderApiClient $provider): int
    {
        if (! $provider->hasApiKey()) {
            $this->error('Save the Data Site Builder API key in owner Settings > Data Site Builder API first. No provider request was made.');

            return self::FAILURE;
        }

        $network = $this->argument('network');
        if ($network !== null) {
            $network = strtolower((string) $network);
            if (! in_array($network, ['mtn', 'mtn_xpress', 'telecel', 'airteltigo'], true)) {
                $this->error('Network must be mtn, mtn_xpress, telecel, or airteltigo. No provider request was made.');

                return self::FAILURE;
            }
        }

        $type = $this->argument('type');
        if ($type !== null) {
            $type = strtolower((string) $type);
            if (! in_array($type, ['cheap', 'instant'], true)) {
                $this->error('Type must be cheap or instant. No provider request was made.');

                return self::FAILURE;
            }
        }

        try {
            $response = $provider->catalog($network, $type);
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage().' No data purchase was submitted.');

            return self::FAILURE;
        } catch (Throwable $exception) {
            $this->error('Data Site Builder catalogue lookup failed ('.$exception::class.'). No data purchase was submitted.');

            return self::FAILURE;
        }

        if ($response['http_status'] < 200 || $response['http_status'] >= 300 || ! is_array($response['body'])) {
            $this->error('Data Site Builder did not return a successful JSON catalogue. HTTP '.$response['http_status'].'; detected key type: '.$provider->keyMode().'. No purchase was submitted.');

            return self::FAILURE;
        }

        $bundles = $response['body']['data']['bundles'] ?? null;
        if (($response['body']['status'] ?? null) !== 'success' || ! is_array($bundles)) {
            $this->error('Data Site Builder returned an unexpected catalogue response; detected key type: '.$provider->keyMode().'. No purchase was submitted.');

            return self::FAILURE;
        }

        $this->line(json_encode($response['body'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $this->newLine();
        $this->comment('Credential type detected: '.$provider->keyMode().'. Read-only catalogue request only; no wallet balance was queried and no purchase was submitted.');

        return self::SUCCESS;
    }
}
