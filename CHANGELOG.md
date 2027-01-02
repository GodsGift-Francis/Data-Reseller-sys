# Changelog

## B1: repo is the deployable app (2027-01-02)

Owner decision: commit the full Laravel skeleton. The generated app that
`bootstrap.sh` used to produce (Laravel 12, Filament v4, Spatie Permission,
Horizon, Livewire, Pest, Larastan, Pint — same versions bootstrap installed)
now lives at the repo root: `composer.json`/`composer.lock`, `artisan`,
`bootstrap/`, full `config/`, `public/`, `package.json`/`package-lock.json`,
`vite.config.js`, `phpunit.xml`, skeleton migrations/factories, and the
Spatie permission migration (renamed to a fixed
`2026_01_01_000017_create_permission_tables.php`). All Datari code, tests and
docs preserved; `stubs/bootstrap-app.php` became the real `bootstrap/app.php`
(trusted proxies included) and `stubs/` is gone.

- `bootstrap.sh` is a retired stub that points at README/DEPLOY.
- Clone -> `composer install` -> `npm ci && npm run build` ->
  `cp .env.example .env` -> `key:generate` -> migrate/seed (SQLite) -> serve
  is the local path; clone -> `.env.production.example` ->
  `docker compose up -d --build` is production. `.env.example` therefore
  defaults to SQLite + database cache/queue/session locally.
- `deploy.sh` is now git-pull + Docker rebuild in the repo root (no source
  sync); DEPLOY.md/README/GO-LIVE rewritten to match.
- `.gitignore` merged (skeleton + Datari): `vendor`, `node_modules`, `.env`,
  `public/build`, Filament published assets, storage artifacts, sqlite files.
  Built assets are built in Docker/CI, never committed. No secrets committed
  (key-pattern grep clean except dummy `sk_test_secret` in tests).
- `datari-ci.yml` at repo root holds the new, simpler CI workflow for the
  owner to paste into `.github/workflows/ci.yml` (Muse's GitHub App cannot
  push workflow files): checkout -> PHP 8.3 + Node 22 -> composer/npm install
  + build -> `bash verify.sh`.
- Verified from a fresh clone of the branch: install, build, env, key,
  migrate + seed, verify gate green (92 tests).

## Deploy blockers B2–B6 + gaps (2027-01-02)

Within the current bootstrap shape (repo = source, generated app = deploy
unit; the B1 repo-shape decision is still the owner's). Docker was not
available on the build machine, so container behaviour is validated by
reading + YAML/shell checks + a clean bootstrap, not by running Docker.

- **B2 assets:** multi-stage Dockerfile — Node stage builds the Vite bundle,
  `filament:assets` runs at image build, and a dedicated `web` (nginx) stage
  serves the exact `public/` from the app image. Host `public/` is no longer
  bind-mounted over the built assets; `storage/` is mounted read-only into
  web so the `public/storage` symlink resolves.
- **B3 secrets:** `.dockerignore` excludes `.env*` (examples excepted), `.git`,
  `vendor`, `node_modules`, `public/build`, and runtime state. Runtime
  secrets come from `env_file` only.
- **B4 exposure:** web port published as `127.0.0.1:8080:80` — Docker ports
  bypass UFW, so the app (admin included) is no longer reachable over plain
  HTTP on the server IP. Caddy on the host is the sole public entry.
- **B5 deploy:** `deploy.sh` rewritten for the Docker/generated-app flow —
  optional `SRC_DIR` pull + overlay sync, image build before downtime,
  maintenance mode, migrate on the new image, recreate app/worker/web
  (clears php-fpm opcache), cache rebuild, health check against
  `http://127.0.0.1:8080/health` with retries. No default `DEPLOY_SECRET`
  (unset/placeholder aborts), production `APP_DEBUG=true` aborts, concurrent
  deploys refused via `flock`. `bootstrap.sh` now copies `deploy.sh`,
  `DEPLOY.md`, `.dockerignore` and both env examples into the generated app.
- **B6 proxies:** `trustProxies` in `stubs/bootstrap-app.php` via
  `App\Support\TrustedProxies` — loopback + private ranges by default
  (Caddy -> nginx -> php-fpm), `TRUSTED_PROXIES` env override (`*`/`none`/
  CIDR list); nginx forwards `X-Forwarded-*` to php-fpm. Tests prove real
  client IP/https from a Docker hop and that public spoofing is ignored.
- **Gaps:** worker/app wait for healthy Redis (healthcheck added); Redis
  `--maxmemory` (512mb default) + `noeviction`, optional `REDIS_PASSWORD`;
  compose refuses to start without `DB_PASSWORD`; log rotation on all
  services; scheduler aligns to the minute; worker `stop_grace_period`
  matches Horizon. `.env.example` is production-safe (debug off, info logs,
  `FILESYSTEM_DISK=public` instead of the uninstalled Cloudinary trap) and
  `.env.production.example` is the fill-in template. Seeder refuses
  empty/placeholder owner password in production and never resets an
  existing owner's password on re-seed. Backups: `flock`, `.env` loaded
  safely under cron, storage archive, `.env`/APP_KEY backed up only
  encrypted (age/GPG), offsite rsync, and a new `restore-drill.sh` that
  restores into a scratch database — never the live one. DEPLOY.md now
  describes the clone -> bootstrap -> compose sequence that works today and
  the real `/health` semantics.

## Sprint 2 Paystack test-drill fixes — async refund status (2027-01-02)

Real Paystack test-mode drills (MoMo charge, signed webhook, unfaked refund)
proved the payment path and exposed that a refund Paystack *accepts* is only
`pending` at the processor. Marking the order refunded on accept would strand
the customer if the refund later failed.

- **Refund status tracking:** new `refund_pending` order status; provider
  refund id, our refund reference (`DTR-RFD-{order}-{attempt}`), status,
  requested/checked timestamps and failure reason stored on the order
  (migration 000016). Only `processed` marks the order refunded
  (`refunded_at`, lifetime-value decrement, customer SMS); accept sends a
  "refund started" SMS and already removes the order from revenue.
- **Resolution:** signed Paystack `refund.pending` / `refund.processing` /
  `refund.processed` / `refund.failed` webhooks (amount + currency checked),
  plus polling fallback — `refunds:retry` polls pending refunds via
  `GET /refund/{id}` before retrying. Conditional transitions make
  webhook/poll/duplicate races resolve exactly once.
- **Failure path:** `refund.failed` (or `needs-attention`) flips the order
  back to failed, alerts the owner (SMS + CRITICAL log), and requeues the
  F1 retry sweep with backoff.
- **Visibility:** Refund section + Needs-attention tab in admin,
  `refund_pending_orders` / `stale_refund_pending_orders` in `/health`
  (degraded past `refunds.pending_alert_hours`, default 72), pending/stale
  refunds listed by `reconcile` (stale fails the run).
- **MoMo fixes:** AirtelTigo provider code is Paystack's `atl` (was `tgo`);
  mtn/vod/atl covered by tests. Immediately-successful charges no longer say
  "Check your phone to approve…". `initialise()` / `verify()` get the same
  explicit 15s HTTP timeout as refund/reconcile.

## Sprint 1 code prep — async delivery (2027-01-02)

Provider-agnostic async delivery, so a real upstream can be wired in Settings
without code changes. Delivery still defaults to the mock driver; no provider
signup, float, or live keys are involved.

- **Async confirmation:** providers that accept first (`PROCESSING`) now leave
  the order in Processing with provider/reference/accepted-at recorded. A
  polling job (exponential backoff, 90-minute default timeout, then
  auto-refund) and a signed webhook (`POST /webhooks/delivery/{primary,secondary}`,
  HMAC-SHA256, per-provider secret/header/payload mapping) resolve it.
  Resolution is a conditional UPDATE, so webhook/poll/duplicate races resolve
  exactly once — one delivered SMS, one refund. A scheduler sweep re-polls
  stranded processing orders; `/health` only alarms once processing outlives
  the confirmation timeout.
- **Failover safety:** an accepted/processing order never fails over (double
  load), a genuinely bad order (validation 4xx, no provider code) never fails
  over, and an empty float (HTTP 402 or insufficient-balance body), outage
  (429/5xx/connection), or this-account auth failure does. Ambiguous soft
  failures are final. The purchase POST is no longer blindly HTTP-retried.
- **Field mapping:** `field_network` (e.g. `networkKey`) from per-bundle
  `provider_network` or the Settings network map; `send_amount` toggle,
  amount source (selling|cost) and unit; blank field names omit the field.
  Status mapping via `status_path` + delivered/processing/failed value lists
  (legacy success_path/success_value still honoured); unknown statuses are
  treated as processing, never guessed.
- **Settings UI:** `failover` driver, full secondary-provider section, balance
  endpoint/path/unit/threshold for both providers (both checked by
  `provider:balance`), async poll settings, webhook secrets (write-only,
  encrypted), and async mock drill outcomes.
- Tests: 77 passing (15 new async/failover/webhook tests, 8 rehearsal-finding tests), Pint and PHPStan
  level 5 clean from a clean bootstrap.

Also fixed from the Sprint 2+4 rehearsal: **F1** refund retry job + scheduled
`refunds:retry` sweep (backoff, owner alert after 5 attempts, customer
"sorting your refund" SMS after 3, non-zero exit while outstanding);
**F2** `reconcile`/`provider:balance` no longer crash on unreachable
endpoints; **F4** explicit 15s timeouts on refund/reconcile/simulate HTTP;
**F3** `paystack:simulate` exits non-zero unless the drill body is exactly
`OK`; **F5** daily cap counts money-at-risk orders (paid/processing/delivered
paid today), not pending/failed/refunded.

Still blocked on the owner: provider choice/signup + API price list, cost +
provider codes for the 30 bundles, Paystack test keys (Sprint 2), and pasting
the corrected `ci.yml` on GitHub (the Muse GitHub App cannot modify workflow
files).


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
