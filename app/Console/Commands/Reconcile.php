<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Services\SettingsService;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Sprint 5. Webhooks get dropped. When one does, Paystack has your customer's money
 * and your system never marked the order paid, so no bundle went out and no refund
 * fired. Nobody notices until the customer complains. This is the daily check that
 * finds those before the customer does.
 *
 * It pulls Paystack's successful transactions for a day and diffs them against orders
 * by reference (order reference is the Paystack reference), then reports two things
 * that should never happen:
 *
 *   MONEY WITHOUT FULFILMENT  a successful charge whose order is not paid/delivered
 *   FULFILMENT WITHOUT MONEY  a paid/delivered order with no matching Paystack charge
 *
 *   php artisan reconcile
 *   php artisan reconcile --date=2026-07-16
 */
class Reconcile extends Command
{
    protected $signature = 'reconcile {--date=}';

    protected $description = 'Diff Paystack charges against orders for a day and report any gap.';

    public function handle(SettingsService $settings): int
    {
        $date = $this->option('date') ? Carbon::parse($this->option('date')) : Carbon::today();
        $secret = (string) ($settings->get('payments.paystack_secret') ?: config('services.paystack.secret'));

        if ($secret === '') {
            $this->error('No Paystack secret configured.');

            return self::FAILURE;
        }

        $this->info('Reconciling '.$date->toDateString());

        $charges = $this->fetchSuccessfulCharges($secret, $date);

        if ($charges === null) {
            $this->error('Could not reach Paystack. Nothing reconciled.');

            return self::FAILURE;
        }

        $ourOrders = Order::whereDate('created_at', $date)->get()->keyBy('reference');

        $moneyWithoutFulfilment = [];
        foreach ($charges as $ref => $amount) {
            $order = $ourOrders->get($ref);

            $fulfilled = $order
                && in_array($order->status, [OrderStatus::Paid, OrderStatus::Processing, OrderStatus::Delivered], true)
                && $order->refunded_at === null;

            if (! $fulfilled) {
                $moneyWithoutFulfilment[$ref] = $amount;
            }
        }

        $fulfilmentWithoutMoney = $ourOrders
            ->filter(fn (Order $o) => in_array($o->status, [OrderStatus::Paid, OrderStatus::Delivered], true)
                && $o->refunded_at === null
                && ! isset($charges[$o->reference]))
            ->keys();

        /* Refunds accepted by Paystack but not yet processed: visible here
           so a stuck reversal is found by reconcile, not by the customer.
           Stale ones (past refunds.pending_alert_hours) fail the run. */
        $refundPending = Order::where('status', OrderStatus::RefundPending->value)
            ->orderBy('refund_requested_at')
            ->get();
        $alertHours = max(1, (int) $settings->get('refunds.pending_alert_hours', 72));
        $staleRefundPending = $refundPending
            ->filter(fn (Order $o): bool => $o->refund_requested_at !== null
                && $o->refund_requested_at->lt(now()->subHours($alertHours)));

        $this->newLine();
        $this->line('Paystack successful charges: '.count($charges));
        $this->line('Our orders that day:         '.$ourOrders->count());
        $this->line('Refunds pending at Paystack: '.$refundPending->count().' (stale: '.$staleRefundPending->count().')');

        foreach ($refundPending as $pending) {
            $this->line('  REFUND PENDING '.$pending->reference.'  GHS '
                .number_format($pending->selling_price_pesewas / 100, 2)
                .'  since '.($pending->refund_requested_at?->toDateTimeString() ?? 'unknown'));
        }

        if ($staleRefundPending->isNotEmpty()) {
            Log::critical('Reconcile found stale pending refunds', [
                'references' => $staleRefundPending->pluck('reference')->all(),
            ]);
        }

        if ($moneyWithoutFulfilment === [] && $fulfilmentWithoutMoney->isEmpty() && $staleRefundPending->isEmpty()) {
            $this->info('Clean. Every charge has a fulfilled order and every fulfilled order has a charge.');

            return self::SUCCESS;
        }

        if ($moneyWithoutFulfilment !== []) {
            $this->error('MONEY WITHOUT FULFILMENT (customer paid, nothing delivered):');
            foreach ($moneyWithoutFulfilment as $ref => $amount) {
                $this->line('  '.$ref.'  GHS '.number_format($amount / 100, 2));
            }
            Log::critical('Reconcile found paid charges with no fulfilment', [
                'date' => $date->toDateString(),
                'references' => array_keys($moneyWithoutFulfilment),
            ]);
        }

        if ($fulfilmentWithoutMoney->isNotEmpty()) {
            $this->warn('FULFILMENT WITHOUT MONEY (delivered, no matching charge):');
            foreach ($fulfilmentWithoutMoney as $ref) {
                $this->line('  '.$ref);
            }
        }

        /* Non-zero exit so a cron wrapper or CI can alert on a bad reconciliation. */
        return self::FAILURE;
    }

    /**
     * @return array<string,int>|null reference => amount in pesewas, or null on failure
     */
    private function fetchSuccessfulCharges(string $secret, Carbon $date): ?array
    {
        $charges = [];
        $page = 1;

        do {
            try {
                $response = Http::withToken($secret)->acceptJson()->timeout(15)->get('https://api.paystack.co/transaction', [
                    'status' => 'success',
                    'perPage' => 100,
                    'page' => $page,
                    'from' => $date->copy()->startOfDay()->toIso8601String(),
                    'to' => $date->copy()->endOfDay()->toIso8601String(),
                ]);
            } catch (ConnectionException $e) {
                /* Unreachable Paystack is a clean failure, not a crash (F2). */
                Log::warning('Reconcile could not reach Paystack', ['error' => $e->getMessage()]);

                return null;
            }

            if ($response->failed()) {
                return null;
            }

            foreach ($response->json('data', []) as $tx) {
                if (($tx['status'] ?? '') === 'success' && ! empty($tx['reference'])) {
                    $charges[$tx['reference']] = (int) $tx['amount'];
                }
            }

            $pageCount = (int) $response->json('meta.pageCount', 1);
            $page++;
        } while ($page <= $pageCount && $page <= 20);   /* hard stop, never loop forever */

        return $charges;
    }
}
