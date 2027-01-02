# Datari

One unified Laravel 12 + FilamentPHP v4 application. Every module lives in this
codebase and shares auth, database, design system, settings and user management.

## What is built

| Area | State |
| --- | --- |
| Schema: networks, products, customers, orders, settings, audit_logs | built |
| Money as integer pesewas (`App\Support\Money`) | built |
| Base price and profit confidentiality | built, test-enforced |
| Ghana MSISDN validation and network routing (NCA numbering plan) | built |
| Roles and permissions (super_admin, admin, support, customer) | built |
| Filament admin panel, Product Management, Network Management | built |
| Dashboard stats (revenue, customers, profit for owner only) | built |
| Audit log observer | built |
| Order service with price snapshotting | built |
| Docker, Compose, Nginx, PHP-FPM, Supervisor, GitHub Actions | built |
| Seeded catalogue: 30 real bundles across MTN, Telecel, AirtelTigo | built |

| Orders: Filament resource, tabs, one-click retry delivery | built |
| Customer Portal: Livewire buy flow, network auto-detection, order status | built |
| Payments: Paystack init, signed webhook, amount verification, idempotency | built |
| Delivery: queued job behind a `DataProvider` interface (mock provider for now) | built |
| WhatsApp: Cloud API service, signed webhook, order-by-chat state machine | built |
| AI Content Studio and AI Business Assistant (Anthropic) | built |
| Banner Studio (Intervention Image) | built |
| Campaign Manager (audience segments, approved templates, throttled send) | built |
| Social automation via n8n webhook | built |
| Analytics: revenue chart, best sellers, stats | built |
| Settings page (encrypted secrets), Users, Audit Logs | built |
| Scheduler: scheduled campaigns, stuck-order alarm, audit log pruning | built |

Read **AUDIT.md**. It lists the eight bugs found and fixed in the audit pass, the
security decisions, and the ten upgrades worth doing next, in order.

| Delivery: configurable HTTP reseller provider, async accept→poll/webhook confirmation, auto-refund on permanent failure/timeout | built |
| Failover safety: never after accept, empty-float (402) fails over, bad orders never shopped around | built, test-enforced |
| Refunds: automatic, idempotent, SMS-notified, removed from revenue; async `refund_pending` resolved by `refund.*` webhooks + polling, failure requeues retry | built |
| USSD: `*415*13*1226#` served by the same state machine as WhatsApp | built |
| SMS confirmations (Arkesel) | built |
| Horizon, with delivery on its own queue | built |
| Two-factor auth on the admin panel | built |
| `/health` that alarms on undelivered paid orders | built |
| Backups, `deploy.sh`, Ubuntu deployment guide | built |

## Going live

The whole go-live path is broken into sprints with the exact commands and settings for
each in **GO-LIVE.md**. The tooling those sprints need is built in:

| Tool | Sprint | What it does |
| --- | --- | --- |
| `bash verify.sh` | 0 | Pint, PHPStan, fresh migrate, tests, in one gate |
| `php artisan delivery:test {sku} {number} --dry/--live` | 1, 4 | Fire the provider directly, no payment, to validate the upstream |
| `php artisan paystack:simulate {ref}` | 2 | Signed test webhook to the local endpoint, no tunnel needed |
| Mock outcome setting | 4 | Rehearse permanent/transient/soft failures and async processing/timeout; watch auto-refund fire |
| `php artisan reconcile` | 5 | Diff Paystack charges against orders; flag money without fulfilment |
| `php artisan provider:balance` | 5 | Alert before the upstream float runs dry |
| Kill switch + daily cap (Settings > Orders) | 6 | Halt orders instantly; bound the blast radius |
| `failover` driver + `delivery.secondary.*` | 7 | Fall through to a second upstream on outage/empty float, never after accept |

## Before you take a single live cedi

The delivery driver defaults to **mock**, which returns success without loading
anything. That default is deliberate. Two things must happen first, in this order:

1. **Catalogue > Cost prices**: fill in the cost, provider code, and provider
   network value (where the provider needs one, e.g. DataHub `networkKey`) for
   all 30 bundles. Without costs, every profit figure is wrong. Without
   provider codes, delivery fails permanently.
2. **Settings > Delivery**: switch the driver to `http`, point it at your
   reseller, map the async status values + status endpoint/webhook secret, and
   watch one real bundle land on a real phone.

Then read **DEPLOY.md** and work the checklist. Then switch Paystack to live keys.

## The one rule that governs the money

Base prices and profit are never displayed on a customer surface. This is
enforced in four independent places, so no single careless edit can leak it:

1. `Product::$hidden` and `Order::$hidden` drop the cost from every serialisation
2. `App\Http\Resources\ProductResource` (public API) has no cost field at all
3. `ProductPolicy::viewMargin()` gates the Filament cost column and profit stat to `super_admin`
4. `tests/Feature/PriceConfidentialityTest.php` fails the build if any of the above regresses

Prices are stored as integer pesewas, never floats. The single conversion
boundary is the Filament create/edit page.

## Setup

The repo root is the deployable Laravel app (since B1, 2027-01-02;
`bootstrap.sh` is retired). Local, no services needed (SQLite):

    git clone <your-repo> datari && cd datari
    composer install
    npm ci && npm run build
    cp .env.example .env
    php artisan key:generate
    touch database/database.sqlite
    php artisan migrate --seed
    php artisan serve

Admin panel: `/admin`. Credentials come from `OWNER_EMAIL` / `OWNER_PASSWORD` in `.env`.

Docker (production shape, Postgres + Redis + Horizon):

    cp .env.production.example .env   # fill DB_PASSWORD, DEPLOY_SECRET, APP_KEY, ...
    docker compose up -d --build
    docker compose exec app php artisan migrate --seed

Web is published on `127.0.0.1:8080` only; see **DEPLOY.md** for Caddy/TLS,
backups, and the deploy flow.

## Price list

`database/data/prices.json` holds the catalogue. Prices are data, not code, so a
supplier change is a JSON edit and a re-seed rather than a deploy:

    php artisan db:seed --class=ProductSeeder

`base_cedis` is currently 0 for all 30 bundles because the cost list was not
supplied. Profit reporting reads as full margin until those are filled in.
`validity_days: 0` means non-expiry.

## Business constants

    USSD:     *415*13*1226#
    WhatsApp: 0537054673

Both live in the `settings` table (seeded), not hardcoded in blades.

## Verify before trusting

    bash verify.sh

Pint, PHPStan (Larastan level 5), fresh migrate + seed on a scratch SQLite
database, and the full test suite (92 tests) in one gate. It must be green
before anything downstream is real. That proves the code runs; it does not
prove delivery — the driver still defaults to **mock** until the Sprint 1
steps above are done.
