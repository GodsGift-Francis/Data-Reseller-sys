# Changelog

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
