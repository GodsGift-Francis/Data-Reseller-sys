<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\OrderChannel;
use App\Services\OrderingFlow;
use App\Services\SettingsService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Dial the USSD short code locally from the terminal to test every screen,
 * pagination page, confirmation step, and order status lookup without an
 * aggregator tunnel.
 *
 *   php artisan ussd:simulate 0244123456
 */
class SimulateUssd extends Command
{
    protected $signature = 'ussd:simulate {msisdn=0244123456 : Caller phone number}';

    protected $description = 'Interactively simulate a USSD session against the real OrderingFlow state machine.';

    public function handle(OrderingFlow $flow, SettingsService $settings): int
    {
        $msisdn = (string) $this->argument('msisdn');
        $code = (string) $settings->get('business.ussd', '*415*13*1226#');
        $brand = (string) $settings->get('business.name', 'Datari');
        $sessionId = 'SIM-' . Str::upper(Str::random(6));

        $this->info("Dialling {$code} from {$msisdn} (Session {$sessionId})...");
        $this->newLine();

        $state = ['step' => 'menu'];
        $this->renderScreen("{$brand}\n1. Buy for my line\n2. Buy for another line\n3. Track order", true);

        while (true) {
            $input = (string) $this->ask('Reply (or type q to hang up)');
            if (strtolower(trim($input)) === 'q') {
                $this->line('<comment>Session ended by user.</comment>');

                return self::SUCCESS;
            }

            $result = $flow->advance($state, $input, $msisdn, OrderChannel::Ussd);
            $state = $result['state'];

            $this->renderScreen($result['reply'], ! $result['terminal']);

            if ($result['terminal']) {
                return self::SUCCESS;
            }
        }
    }

    private function renderScreen(string $message, bool $open): void
    {
        $len = mb_strlen($message);
        $tag = $open ? '<info>CONTINUE</info>' : '<comment>END</comment>';

        $this->line('┌────────────────────────────────────────┐');
        foreach (explode("\n", $message) as $line) {
            $this->line('│ ' . $line);
        }
        $this->line('└────────────────────────────────────────┘');
        $this->line("Status: {$tag}  |  Length: {$len}/160 chars");
        $this->newLine();
    }
}
