<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\OrderChannel;
use App\Models\Customer;
use App\Models\Network;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The ordering conversation, with no transport in it.
 *
 * WhatsApp and USSD share this state machine so prices and validation can never
 * drift apart across channels. USSD adds pagination (4 bundles per screen to respect
 * the 160-char handset limit), an explicit confirmation step to prevent keypad typos,
 * order status lookup, and SMS/MoMo-prompt payment completion.
 *
 * A deliberate state machine, not an LLM: an AI that hallucinates a 50GB bundle at
 * 5 cedis costs real money. The AI answers questions. This takes orders.
 *
 * @phpstan-type FlowState array{step?: string, recipient?: string, menu?: array<int>, page?: int, product_id?: int}
 */
class OrderingFlow
{
    private const USSD_PAGE_SIZE = 4;

    public function __construct(
        private readonly MsisdnService $msisdns,
        private readonly OrderService $orders,
        private readonly PaymentService $payments,
        private readonly SmsService $sms,
        private readonly SettingsService $settings,
    ) {
    }

    /**
     * @param  array  $state  the conversation so far, empty on first contact
     * @return array{state: array, reply: string, terminal: bool, checkout_url: ?string, order_reference: ?string}
     */
    public function advance(array $state, string $input, string $buyerMsisdn, OrderChannel $channel): array
    {
        $input = trim($input);

        if (in_array(strtolower($input), ['cancel', 'stop', 'restart', 'menu'], true)) {
            return $this->result([], 'Cancelled. Send the number you want to load, for example 0244123456.', false);
        }

        if ($input === '0' && ($state['step'] ?? 'number') !== 'track') {
            if ($channel === OrderChannel::Ussd) {
                $brand = (string) $this->settings->get('business.name', 'Datari');

                return $this->result(
                    ['step' => 'menu'],
                    "{$brand}\n1. Buy for my line\n2. Buy for another line\n3. Track order",
                    false,
                );
            }

            return $this->result([], 'Cancelled. Send the number you want to load, for example 0244123456.', false);
        }

        return match ($state['step'] ?? 'number') {
            'menu' => $this->handleUssdMenu($input, $buyerMsisdn),
            'track' => $this->trackOrder($input),
            'bundle' => $this->chooseBundle($state, $input, $buyerMsisdn, $channel),
            'confirm' => $this->confirmOrder($state, $input, $buyerMsisdn, $channel),
            default => $this->takeNumber($state, $input, $channel),
        };
    }

    private function handleUssdMenu(string $input, string $buyerMsisdn): array
    {
        return match ($input) {
            '1' => $this->takeNumber(['step' => 'number'], $buyerMsisdn, OrderChannel::Ussd),
            '2' => $this->result(['step' => 'number'], "Enter number to load\n(e.g. 0244123456)\n0. Menu", false),
            '3' => $this->result(['step' => 'track'], "Enter order ref\n(e.g. DTR-AB12CD34)\n0. Menu", false),
            default => $this->result(
                ['step' => 'menu'],
                "Invalid choice.\n1. Buy for my line\n2. Buy for another line\n3. Track order",
                false,
            ),
        };
    }

    private function trackOrder(string $input): array
    {
        $raw = strtoupper(preg_replace('/\s+/', '', $input) ?? '');

        if ($raw === '0') {
            $brand = (string) $this->settings->get('business.name', 'Datari');

            return $this->result(
                ['step' => 'menu'],
                "{$brand}\n1. Buy for my line\n2. Buy for another line\n3. Track order",
                false,
            );
        }

        $candidates = [$raw];
        if (! str_starts_with($raw, 'DTR-') && ! str_starts_with($raw, 'SDG-')) {
            $candidates[] = 'DTR-' . $raw;
            $candidates[] = 'SDG-' . $raw;
        }

        $order = Order::with('product.network')->whereIn('reference', $candidates)->first();

        if (! $order) {
            return $this->result([], "Order {$raw} not found.\nCheck your SMS ref and dial again.", true);
        }

        $local = $this->msisdns->toLocal($order->recipient_msisdn);
        $price = number_format($order->selling_price_pesewas / 100, 2);

        return $this->result(
            [],
            "Ref: {$order->reference}\n"
            . "{$order->product->network->name} {$order->product->volume_label}\n"
            . "To: {$local}\n"
            . "GHS {$price}\n"
            . "Status: {$order->status->label()}",
            true,
            orderReference: $order->reference,
        );
    }

    private function takeNumber(array $state, string $input, OrderChannel $channel): array
    {
        $msisdn = $this->msisdns->normalise($input);

        if ($msisdn === '') {
            return $this->result(
                ['step' => 'number'],
                "Send the number to load, in the 024... form.\n\nExample: 0244123456",
                false,
            );
        }

        $network = Network::forMsisdn($msisdn);

        if (! $network) {
            return $this->result(
                ['step' => 'number'],
                'That looks like a landline. Data bundles only work on mobile numbers.',
                false,
            );
        }

        $products = Product::active()
            ->where('network_id', $network->id)
            ->orderBy('volume_mb')
            ->get()
            ->values();

        if ($products->isEmpty()) {
            return $this->result(
                [],
                'We have no ' . $network->name . ' bundles right now. Try again later.',
                true,
            );
        }

        $nextState = [
            'step' => 'bundle',
            'recipient' => $msisdn,
            'menu' => $products->pluck('id')->all(),
            'page' => 0,
        ];

        if ($channel === OrderChannel::Ussd) {
            return $this->renderUssdBundlePage($network->name, $products->all(), $nextState);
        }

        $lines = $products
            ->map(fn (Product $p, int $i): string => ($i + 1) . '. ' . $p->volume_label
                . ' GHS ' . number_format($p->selling_price_pesewas / 100, 2))
            ->implode("\n");

        return $this->result(
            $nextState,
            $network->name . " detected.\n\n" . $lines . "\n\nReply with the bundle number.",
            false,
        );
    }

    /**
     * Render a 4-item USSD bundle page guaranteed to stay within 160 chars.
     *
     * @param  array<int, Product>  $products
     */
    private function renderUssdBundlePage(string $networkName, array $products, array $state): array
    {
        $total = count($products);
        $maxPage = max(0, (int) ceil($total / self::USSD_PAGE_SIZE) - 1);
        $page = max(0, min((int) ($state['page'] ?? 0), $maxPage));
        $state['page'] = $page;

        $offset = $page * self::USSD_PAGE_SIZE;
        $slice = array_slice($products, $offset, self::USSD_PAGE_SIZE, true);

        $lines = [$networkName . ' data (' . ($page + 1) . '/' . ($maxPage + 1) . '):'];
        foreach ($slice as $index => $product) {
            $num = $index + 1;
            $price = number_format($product->selling_price_pesewas / 100, 2);
            $lines[] = "{$num}. {$product->volume_label} GHS {$price}";
        }

        $nav = [];
        if ($page > 0) {
            $nav[] = '8.Prev';
        }
        if ($page < $maxPage) {
            $nav[] = '9.Next';
        }
        $nav[] = '0.Menu';
        $lines[] = implode(' ', $nav);

        return $this->result($state, implode("\n", $lines), false);
    }

    private function chooseBundle(array $state, string $input, string $buyerMsisdn, OrderChannel $channel): array
    {
        $menu = $state['menu'] ?? [];
        $recipient = $state['recipient'] ?? null;

        if ($channel === OrderChannel::Ussd && in_array($input, ['8', '9'], true)) {
            $products = Product::with('network')
                ->whereIn('id', $menu)
                ->get()
                ->keyBy('id');

            $ordered = [];
            foreach ($menu as $id) {
                if ($products->has($id)) {
                    $ordered[] = $products->get($id);
                }
            }

            if ($ordered === []) {
                return $this->result([], 'Bundles changed. Dial again to restart.', true);
            }

            $currentPage = (int) ($state['page'] ?? 0);
            $state['page'] = $input === '9' ? $currentPage + 1 : max(0, $currentPage - 1);

            return $this->renderUssdBundlePage($ordered[0]->network->name, $ordered, $state);
        }

        $choice = (int) preg_replace('/\D+/', '', $input);

        if ($choice < 1 || $choice > count($menu)) {
            return $this->result($state, 'Reply with the number next to the bundle, for example 1.', false);
        }

        $product = Product::with('network')->find($menu[$choice - 1]);

        if (! $product || ! $recipient) {
            return $this->result([], 'Something went wrong. Send the number again to start over.', true);
        }

        /* USSD adds an explicit confirmation screen so one keypad slip never triggers
           a real Mobile Money charge. */
        if ($channel === OrderChannel::Ussd) {
            $local = $this->msisdns->toLocal($recipient);
            $price = number_format($product->selling_price_pesewas / 100, 2);

            return $this->result(
                [
                    'step' => 'confirm',
                    'recipient' => $recipient,
                    'menu' => $menu,
                    'page' => (int) ($state['page'] ?? 0),
                    'product_id' => $product->id,
                ],
                "Confirm order:\n{$product->network->name} {$product->volume_label}\nTo: {$local}\nGHS {$price}\n1. Confirm\n2. Cancel",
                false,
            );
        }

        return $this->placeOrderAndNotify($product, $recipient, $buyerMsisdn, $channel);
    }

    private function confirmOrder(array $state, string $input, string $buyerMsisdn, OrderChannel $channel): array
    {
        if ($input === '2') {
            return $this->result([], 'Order cancelled. Nothing was charged.', true);
        }

        if ($input !== '1') {
            return $this->result($state, "Reply:\n1. Confirm order\n2. Cancel", false);
        }

        $product = Product::with('network')->find($state['product_id'] ?? 0);
        $recipient = $state['recipient'] ?? null;

        if (! $product || ! $recipient) {
            return $this->result([], 'Session expired. Dial again to start over.', true);
        }

        return $this->placeOrderAndNotify($product, $recipient, $buyerMsisdn, $channel);
    }

    private function placeOrderAndNotify(Product $product, string $recipient, string $buyerMsisdn, OrderChannel $channel): array
    {
        /* The buyer is who pays; the recipient is whose line gets loaded. They are
           often different (a parent buying for a child) and must not be conflated. */
        $normalisedBuyer = $this->msisdns->normalise($buyerMsisdn) ?: $buyerMsisdn;
        $buyer = Customer::firstOrCreate(['msisdn' => $normalisedBuyer]);

        try {
            $order = $this->orders->place($buyer, $product, $recipient, $channel);
        } catch (\App\Exceptions\OrdersClosedException $e) {
            /* Not an error the customer caused. End the flow gently. */
            return $this->result([], $e->getMessage(), true);
        }

        $price = number_format($product->selling_price_pesewas / 100, 2);
        $localRecipient = $this->msisdns->toLocal($recipient);
        $brand = (string) $this->settings->get('business.name', 'Datari');

        if ($channel === OrderChannel::Ussd) {
            $paymentMode = (string) $this->settings->get('ussd.payment_mode', 'sms_link');

            if ($paymentMode === 'momo_prompt') {
                $payerNetwork = Network::forMsisdn($normalisedBuyer);
                if ($payerNetwork) {
                    try {
                        $charge = $this->payments->chargeMobileMoney($order, $normalisedBuyer, $payerNetwork->code);

                        return $this->result(
                            [],
                            "Ref: {$order->reference}\nGHS {$price} for {$localRecipient}.\nApprove the MoMo prompt on your phone.",
                            true,
                            orderReference: $order->reference,
                        );
                    } catch (Throwable $e) {
                        Log::warning('USSD MoMo prompt failed; falling back to SMS link', [
                            'order' => $order->reference,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            }

            $checkout = $this->payments->initialise($order, route('portal.callback'));
            $url = (string) $checkout['authorization_url'];

            $this->sms->send(
                $normalisedBuyer,
                "{$brand}: Complete GHS {$price} for {$product->network->name} {$product->volume_label} ({$localRecipient}). Pay: {$url} Ref: {$order->reference}",
            );

            return [
                'state' => [],
                'terminal' => true,
                'checkout_url' => $url,
                'order_reference' => $order->reference,
                'reply' => "Order {$order->reference}\n{$product->volume_label} for {$localRecipient}\nGHS {$price}\nPayment link sent by SMS.",
            ];
        }

        $checkout = $this->payments->initialise($order, route('portal.callback'));

        return [
            'state' => [],
            'terminal' => true,
            'checkout_url' => $checkout['authorization_url'],
            'order_reference' => $order->reference,
            'reply' => $product->volume_label . ' for ' . $recipient . ', GHS ' . $price . ".\n\n"
                . "Pay here and it lands automatically:\n" . $checkout['authorization_url'] . "\n\n"
                . 'Ref ' . $order->reference,
        ];
    }

    private function result(
        array $state,
        string $reply,
        bool $terminal,
        ?string $checkoutUrl = null,
        ?string $orderReference = null,
    ): array {
        return [
            'state' => $state,
            'reply' => $reply,
            'terminal' => $terminal,
            'checkout_url' => $checkoutUrl,
            'order_reference' => $orderReference,
        ];
    }
}
