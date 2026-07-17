# Datari: audit and upgrade notes

## Honest status

Every module in the master prompt is implemented. **None of it has been executed.**
The build environment had no PHP runtime and no Composer access, so this is code
review quality, not test-run quality. Run this before you trust any of it:

    vendor/bin/pint --test
    vendor/bin/phpstan analyse
    php artisan test

The tests are the real check. `PriceConfidentialityTest` and `PaymentWebhookTest`
are the two that must never go red.

---

## Bugs found and fixed during the audit

| # | Bug | Why it mattered | Fix |
| --- | --- | --- | --- |
| 1 | Filament actions passed as class strings (`EditAction::class`) instead of instances | Fatal error on page render, every affected table | `EditAction::make()` throughout |
| 2 | `Select::make('network_id')` had both `->relationship()` and `->options()` | The two fight over hydration; the field silently loses its value on edit | Dropped `->relationship()`, kept explicit options |
| 3 | `TextEntry` imported from `Filament\Schemas\Components` | Class does not exist there; order detail page would fatal | Imported from `Filament\Infolists\Components` |
| 4 | `OrderService::place()` accepted any string as the recipient | A typo'd number would be charged for and a bundle loaded onto a stranger's line. Unrecoverable money | Normalises through `MsisdnService` and throws on invalid; also refuses inactive bundles |
| 5 | `Network::forMsisdn()` queried every network on every call | Called once per WhatsApp message and once per portal keystroke. Needless load on the hot path | Cached for a day, busted by `NetworkObserver` |
| 6 | Livewire computed property `products()` mutated `$this->networkId` | Computed properties can re-evaluate; a side effect inside one is a heisenbug | Side effect removed |
| 7 | `SendCampaignJob` fired an `increment()` per recipient | Two writes per message. A 5,000-customer campaign meant 10,000 writes | Counters held in memory, flushed once per 100-customer chunk |
| 8 | Menu built with `Collection::map`'s key as the index | Collection keys are not guaranteed to be 0-based; the wrong bundle could be sold | `->values()` before mapping |

## Security decisions worth knowing about

- **The webhook is the only thing standing between the internet and free data.**
  Three checks run before a bundle is released: Paystack HMAC signature, order is
  still `pending`, and the amount paid equals the amount quoted to the pesewa. All
  three are tested, including a forged-signature case and an underpayment case.
- **Webhook handlers are idempotent.** Paystack retries, and Meta retries harder.
  Replaying a `charge.success` three times credits the customer once. Tested.
- **Secrets are write-only in the Settings UI.** Tokens are stored encrypted and
  are never rendered back into the form, so a screen share cannot leak them.
- **CSRF is off for the two webhook routes only.** They authenticate by signature,
  which is stronger than a session token a machine cannot hold anyway.
- **Cost and profit are gated in four places** (model `$hidden`, API resource,
  `ProductPolicy::viewMargin`, and a test that fails the build on regression).

## Deliberate design calls

- **The AI does not take orders.** A state machine does. An LLM that hallucinates a
  50GB bundle at 5 cedis costs real money; the AI answers questions and writes copy,
  where a mistake is embarrassing rather than expensive.
- **The buyer never picks the network.** The recipient's number picks it. The most
  common costly mistake in this business is loading MTN data onto a Telecel line.
- **WhatsApp campaigns refuse to send without an approved template.** Free-text
  marketing outside a 24-hour window is dropped by Meta, and repeat offences get
  the business number flagged. For a business whose sales channel *is* that number,
  that is an existential risk, so the job refuses rather than tries.
- **Money is integer pesewas everywhere.** One conversion boundary, in the Filament
  form. No float ever touches a price.
- **Delivery is behind a `DataProvider` interface**, currently a mock. Swap one
  binding in `AppServiceProvider` when the reseller API is signed.

---

## The upgrade pass: what was done

| # | Upgrade | How |
| --- | --- | --- |
| 1 | Real delivery | `HttpDataProvider`: endpoint, auth, field names, number format and success condition all come from Settings, because every Ghanaian reseller API is the same shape wearing different clothes. Signing a new supplier is a form, not a code change. Driver still defaults to `mock`, deliberately |
| 2 | Cost prices | New owner-only **Catalogue > Cost prices** page. Every bundle's cost and provider code on one screen. Warns if a cost lands above the selling price, because that is a typo, not a loss leader |
| 3 | Refunds | `RefundService`, and the delivery job now distinguishes transient failure (retry, 4 attempts over 10 minutes) from permanent (stop, refund immediately). Refunds are idempotent, decrement lifetime value, drop out of `revenueBearing`, and SMS the customer before they have to ask. A refund that itself fails logs `CRITICAL` |
| 4 | Horizon | Two queues: `delivery` and `campaigns`. A paid customer never waits behind a 5,000-recipient marketing blast. Wait alarm on delivery is 60 seconds. Dashboard gated to the owner |
| 5 | SMS | `SmsService` (Arkesel). Every delivery and every refund sends one. It costs pesewas and removes most "did it go through" messages, which cost your time |
| 6 | Checkout rate limit | 8 attempts per IP per minute. Pending orders are free to create, which is exactly why they need a limit |
| 7 | USSD | `*415*13*1226#` now has a home. The chat flow was extracted into `OrderingFlow`, a channel-agnostic state machine that WhatsApp and USSD both drive, so the two can never drift apart and sell at different prices. USSD state lives in the cache (90-second sessions), and replies are trimmed on a line boundary to 160 characters so a price is never cut in half |
| 8 | Two-factor | App-based TOTP on the admin panel, with recovery codes. Not SMS: SIM swap is a live problem in Ghana |
| 9 | Health check | `/health` returns **503 when a paid order has gone undelivered for ten minutes**, not just when the web server is down. That is the failure that costs money, so that is what the monitor watches |
| 10 | Dead setting | `settings.show_base_prices` did nothing. Deleted. A setting that does nothing is a lie in the database |

Also added: backup script with a 14-day daily window, a weekly copy kept a year, an
integrity check and optional offsite rsync; `deploy.sh` that fails loudly on a red
health check; `DEPLOY.md` with the Ubuntu path and a pre-flight checklist.

## What is still not real

**`MockDataProvider` is still the default**, and that is on purpose. It returns
success without loading anything. Two things must happen before you take a live cedi:

1. Fill in **Cost prices** (costs and provider codes) for all 30 bundles.
2. Switch **Settings > Delivery** to `http`, point it at your reseller, and watch one
   real bundle land on a real phone.

Do them in that order. A live Paystack key with a half-configured upstream means real
money in and no data out, and the auto-refund will be working overtime.
