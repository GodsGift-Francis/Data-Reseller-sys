<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Order;
use App\Models\Product;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Anthropic Messages API.
 *
 * One hard rule threads through every prompt in this class: the model is given
 * selling prices only. Cost and margin are never placed in a prompt, because a
 * prompt is one bad instruction away from being repeated back to a customer.
 */
class AiService
{
    public function __construct(private readonly SettingsService $settings)
    {
    }

    public function complete(string $prompt, string $system = '', int $maxTokens = 1024): string
    {
        $key = $this->settings->get('ai.api_key') ?: config('services.anthropic.key');

        if (! $key) {
            throw new RuntimeException('No Anthropic API key configured. Add it in Settings.');
        }

        $response = Http::withHeaders([
            'x-api-key' => $key,
            'anthropic-version' => '2023-06-01',
        ])
            ->timeout(60)
            ->post('https://api.anthropic.com/v1/messages', array_filter([
                'model' => $this->settings->get('ai.model') ?: config('services.anthropic.model', 'claude-sonnet-4-6'),
                'max_tokens' => $maxTokens,
                'system' => $system ?: null,
                'messages' => [['role' => 'user', 'content' => $prompt]],
            ]))
            ->throw()
            ->json();

        return collect($response['content'] ?? [])
            ->where('type', 'text')
            ->pluck('text')
            ->implode("\n");
    }

    /** Marketing copy for a bundle. Selling price only. */
    public function marketingCopy(Product $product, string $platform, string $angle = ''): string
    {
        $system = <<<'SYS'
        You write short, punchy marketing copy for Datari, a Ghanaian data bundle reseller.
        Voice: direct, warm, Ghanaian, never corporate. Cedis as GHS. No em dashes. No hashtag spam:
        three at most. Never invent a price, a promo or a delivery time. Never mention cost or profit.
        SYS;

        $prompt = sprintf(
            "Write a %s post for this bundle.\n\nBundle: %s\nNetwork: %s\nVolume: %s\nPrice: GHS %s\nValidity: %s\nUSSD: %s\nWhatsApp: %s\n%s",
            $platform,
            $product->name,
            $product->network->name,
            $product->volume_label,
            number_format($product->selling_price_pesewas / 100, 2),
            $product->validity_label,
            (string) $this->settings->get('business.ussd', '*415*13*1226#'),
            (string) $this->settings->get('business.whatsapp', '+233537054673'),
            $angle !== '' ? "Angle to take: {$angle}" : '',
        );

        return $this->complete($prompt, $system, 600);
    }

    /**
     * The business assistant. It reads aggregates, not the customer list, and it
     * gets margin only because this page is gated to the owner by policy.
     */
    public function businessAnswer(string $question, bool $includeMargin = false): string
    {
        $revenue = (int) Order::revenueBearing()->sum('selling_price_pesewas');
        $orders = Order::revenueBearing()->count();

        $top = Product::query()
            ->withCount(['orders' => fn ($q) => $q->revenueBearing()])
            ->orderByDesc('orders_count')
            ->limit(5)
            ->get()
            ->map(fn (Product $p) => sprintf(
                '%s at GHS %s: %d sold',
                $p->name,
                number_format($p->selling_price_pesewas / 100, 2),
                $p->orders_count,
            ))
            ->implode("\n");

        $context = "Revenue to date: GHS " . number_format($revenue / 100, 2)
            . "\nPaid orders: {$orders}\n\nBest sellers:\n{$top}";

        if ($includeMargin) {
            $profit = (int) Order::revenueBearing()
                ->selectRaw('COALESCE(SUM(selling_price_pesewas - base_price_pesewas), 0) AS p')
                ->value('p');

            $context .= "\n\nProfit to date (confidential, owner only): GHS " . number_format($profit / 100, 2);
        }

        $system = <<<'SYS'
        You are the business analyst for Datari, a Ghanaian data bundle reseller. Answer the
        owner's question from the figures given. Be concrete and short. If the figures do not
        support an answer, say so plainly rather than guessing. Never invent numbers.
        SYS;

        return $this->complete("Figures:\n{$context}\n\nQuestion: {$question}", $system, 900);
    }
}
