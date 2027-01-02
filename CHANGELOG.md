# Changelog

## Sprint 0 — first execution (2027-01-02)

Bootstrapped on PHP 8.3 / Laravel 12 and ran the verify gate for the first
time: Pint clean, PHPStan (Larastan level 5, new `phpstan.neon`) clean,
migrate + seed on SQLite clean (30 bundles), 54 tests / 124 assertions passing,
portal + `/health` + `/admin/login` + catalogue API smoke-checked.

### Fixed
- Orders list tabs imported `Filament\Resources\Components\Tab`, which does
  not exist in Filament v4; now `Filament\Schemas\Components\Tabs\Tab`.
- Model property/relation/accessor annotations so PHPStan sees the enum casts
  and accessors the code already relied on (95 level-5 errors to zero).
- Pint formatting across the codebase.
- `bootstrap.sh` now copies `verify.sh` + `phpstan.neon`, appends the missing
  Datari `.env` keys with local-safe defaults, normalises the generated
  `bootstrap/providers.php`, and builds frontend assets (the portal 500s
  without a Vite manifest).
- `verify.sh` migrates against a throwaway SQLite file instead of
  `--env=testing`, which without `.env.testing` would have run
  `migrate:fresh` against the configured database.

Delivery still defaults to the mock driver. Sprint 1 (cost prices, provider
codes, upstream API) is unchanged and still required before live money.

## Go-live tooling (Sprints 0-7)

Built the tooling each go-live sprint depends on: `verify.sh` gate; `delivery:test`
isolation harness (dry preview and live send); drill-capable mock provider for
rehearsing failures; `paystack:simulate` for signed local webhook tests; `reconcile`
to diff Paystack charges against orders; `provider:balance` low-float alarm; an orders
kill switch and daily cap enforced at the single order chokepoint; and a `failover`
delivery driver that falls through to a `delivery.secondary.*` provider on an outage.
`HttpDataProvider` is now prefix-driven so primary and secondary share one class. Full
runbook in GO-LIVE.md. Tests added for controls, drills, and failover.

## Rebrand and hardening pass

- Renamed the platform to **Datari** across UI, seeds, SMS sender, infra identifiers,
  and docs. USSD `*415*13*1226#` and the WhatsApp number are unchanged.

### Fixed
- **Payment race**: `markPaid` was a check-then-act, so the Paystack webhook and the
  browser callback could both credit the same order, doubling lifetime value and
  dispatching delivery twice. It is now a single conditional UPDATE that only the
  winning request acts on. Regression test added.
- **Refund relation loading**: `RefundService` now loads the relations it needs
  itself, so the Filament refund action cannot trip a lazy-loading violation.

### Present in this build
- Configurable HTTP delivery provider with transient/permanent failure handling and
  automatic refund on permanent failure.
- Refunds: automatic, idempotent, SMS-notified, removed from revenue.
- USSD and WhatsApp ordering share one channel-agnostic state machine.
- SMS confirmations (Arkesel) on delivery and refund.
- Horizon with delivery on its own queue; 2FA on the admin panel.
- `/health` that returns 503 on undelivered-paid-order backlog.
- Backups, deploy script, Ubuntu deployment guide.

### Not yet real, by design
- Delivery driver defaults to `mock`. Fill in Cost prices (cost + provider code)
  and switch Settings > Delivery to `http` before taking live money.
