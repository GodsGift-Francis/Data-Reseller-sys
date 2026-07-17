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

| Delivery: configurable HTTP reseller provider, auto-refund on permanent failure | built |
| Refunds: automatic, idempotent, SMS-notified, removed from revenue | built |
| USSD: `*415*13*1226#` served by the same state machine as WhatsApp | built |
| SMS confirmations (Arkesel) | built |
| Horizon, with delivery on its own queue | built |
| Two-factor auth on the admin panel | built |
| `/health` that alarms on undelivered paid orders | built |
| Backups, `deploy.sh`, Ubuntu deployment guide | built |

## Before you take a single live cedi

The delivery driver defaults to **mock**, which returns success without loading
anything. That default is deliberate. Two things must happen first, in this order:

1. **Catalogue > Cost prices**: fill in the cost and the provider code for all 30
   bundles. Without costs, every profit figure is wrong. Without provider codes,
   delivery fails permanently.
2. **Settings > Delivery**: switch the driver to `http`, point it at your reseller,
   and watch one real bundle land on a real phone.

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

    ./bootstrap.sh                 # creates the Laravel 12 skeleton and installs this code
    cd datari
    php artisan migrate --seed

Admin panel: `/admin`. Credentials come from `OWNER_EMAIL` / `OWNER_PASSWORD` in `.env`.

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

This code was written without a PHP runtime available, so it has not been
executed. Run this first and fix anything it flags:

    vendor/bin/pint --test
    vendor/bin/phpstan analyse
    php artisan test

The Filament v4 API (`Filament\Schemas\Schema`, `recordActions()`, unified
`Filament\Actions`) is new. If a signature has moved, the resources are the only
files affected.

## CI

The GitHub Actions workflow ships at `ci/ci.yml` rather than `.github/workflows/`
because the token used for the initial push lacked `workflow` scope. To enable CI,
move it into place with a workflow-scoped token:

    mkdir -p .github/workflows && git mv ci/ci.yml .github/workflows/ci.yml
    git commit -m "Enable CI" && git push
