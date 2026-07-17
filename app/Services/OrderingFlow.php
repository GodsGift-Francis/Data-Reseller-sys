<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\OrderChannel;
use App\Models\Customer;
use App\Models\Network;
use App\Models\Product;

/**
 * The ordering conversation, with no transport in it.
 *
 * WhatsApp and USSD ask the customer the same three questions in the same order:
 * which number, which bundle, confirm. Writing that twice would guarantee the two
 * drift apart, and the day they drift is the day one of them sells a bundle at the
 * wrong price. So the flow lives here, once, as a pure function of state plus input,
 * and each transport only knows how to carry text.
 *
 * A deliberate state machine, not an LLM: an AI that hallucinates a 50GB bundle at
 * 5 cedis costs real money. The AI answers questions. This takes orders.
 *
 * @phpstan-type FlowState array{step?: string, recipient?: string, menu?: array<int>}
 * @phpstan-type FlowResult array{state: array, reply: string, terminal: bool, checkout_url?: string}
 */
class OrderingFlow
{
    public function __construct(
        private readonly MsisdnService $msisdns,
        private readonly OrderService $orders,
        private readonly PaymentService $payments,
    ) {
    }

    /**
     * @param  array  $state  the conversation so far, empty on first contact
     * @return array{state: array, reply: string, terminal: bool, checkout_url: ?string}
     */
    public function advance(array $state, string $input, string $buyerMsisdn, OrderChannel $channel): array
    {
        $input = trim($input);

        if (in_array(strtolower($input), ['cancel', 'stop', 'restart', 'menu', '0'], true)) {
            return $this->result([], 'Cancelled. Send the number you want to load, for example 0244123456.', false);
        }

        return match ($state['step'] ?? 'number') {
            'bundle' => $this->chooseBundle($state, $input, $buyerMsisdn, $channel),
            default => $this->takeNumber($state, $input),
        };
    }

    private function takeNumber(array $state, string $input): array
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

        $lines = $products
            ->map(fn (Product $p, int $i): string => ($i + 1) . '. ' . $p->volume_label
                . ' GHS ' . number_format($p->selling_price_pesewas / 100, 2))
            ->implode("\n");

        return $this->result(
            [
                'step' => 'bundle',
                'recipient' => $msisdn,
                'menu' => $products->pluck('id')->all(),
            ],
            $network->name . " detected.\n\n" . $lines . "\n\nReply with the bundle number.",
            false,
        );
    }

    private function chooseBundle(array $state, string $input, string $buyerMsisdn, OrderChannel $channel): array
    {
        $menu = $state['menu'] ?? [];
        $recipient = $state['recipient'] ?? null;
        $choice = (int) preg_replace('/\D+/', '', $input);

        if ($choice < 1 || $choice > count($menu)) {
            return $this->result($state, 'Reply with the number next to the bundle, for example 3.', false);
        }

        $product = Product::with('network')->find($menu[$choice - 1]);

        if (! $product || ! $recipient) {
            return $this->result([], 'Something went wrong. Send the number again to start over.', true);
        }

        /* The buyer is who pays; the recipient is whose line gets loaded. They are
           often different (a parent buying for a child) and must not be conflated. */
        $buyer = Customer::firstOrCreate(['msisdn' => $this->msisdns->normalise($buyerMsisdn) ?: $buyerMsisdn]);

        try {
            $order = $this->orders->place($buyer, $product, $recipient, $channel);
        } catch (\App\Exceptions\OrdersClosedException $e) {
            /* Not an error the customer caused. End the flow gently. */
            return $this->result([], $e->getMessage(), true);
        }

        $checkout = $this->payments->initialise($order, route('portal.callback'));

        $price = number_format($product->selling_price_pesewas / 100, 2);

        return [
            'state' => [],
            'terminal' => true,
            'checkout_url' => $checkout['authorization_url'],
            'reply' => $product->volume_label . ' for ' . $recipient . ', GHS ' . $price . ".\n\n"
                . "Pay here and it lands automatically:\n" . $checkout['authorization_url'] . "\n\n"
                . 'Ref ' . $order->reference,
        ];
    }

    private function result(array $state, string $reply, bool $terminal): array
    {
        return ['state' => $state, 'reply' => $reply, 'terminal' => $terminal, 'checkout_url' => null];
    }
}
