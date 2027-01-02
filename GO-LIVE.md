# Datari go-live runbook

The governing rule: never have live money coming in without proven data going out.
Work the sprints in order. Do not skip to a live Paystack key.

Every tool referenced here now exists in the codebase.

## Sprint 0 — Make it run

    git clone <your-repo> datari && cd datari
    composer install && npm ci && npm run build
    cp .env.example .env && php artisan key:generate
    touch database/database.sqlite && php artisan migrate --seed
    bash verify.sh

Pint, PHPStan, a fresh migration, and the full test suite in one gate. It must
be green before anything else. (The repo root is the app since B1;
`bootstrap.sh` is retired.)

## Sprint 1 — Prove delivery, no money involved

1. Choose an upstream. Research (SPRINT1-PREP.md, 2027-01-02) recommends DataHub
   Ghana as primary and HashCommerceGH as failover; Xpresportal/1Get could not be
   verified as public Ghana reseller APIs and Hubnet has no public docs, so if you
   already have an account/docs for those, that changes the choice. Get the API
   price list at your account tier before filling cost prices.
2. In Settings > Delivery, set the driver to `http` and fill the endpoint, auth, and
   field mapping. Leave Paystack alone. Credible providers are asynchronous
   (accept `PROCESSING`, confirm later), and the driver now handles that: set
   `status_path` + delivered/processing/failed values, the status endpoint for
   polling and/or the webhook secret for `POST /webhooks/delivery/primary`
   (HMAC-SHA256, header configurable). If the provider needs a network field
   (e.g. DataHub `networkKey`), set `field_network` plus the network map, or a
   per-bundle `provider_network` on Cost prices. If it documents no amount
   field, turn `send_amount` off.
3. On Catalogue > Cost prices, set every bundle's cost, `provider_code`, and
   `provider_network` where the provider needs one.
4. Preview the request without sending anything:

       php artisan delivery:test MTN-1GB-30D 0244123456 --dry

   Fix the field mapping in Settings until the printed body matches what the provider
   expects.
5. Send one real bundle to your own phone:

       php artisan delivery:test MTN-1GB-30D 0244123456 --live

An async provider will answer `PROCESSING` first: the order stays in Processing
and the poller (backoff, 90-minute default timeout, then auto-refund) or the
signed webhook confirms it. Accepted orders are never retried or failed over —
that is what prevents a double load. When the bundle lands and the order flips
to Delivered, Sprint 1 is done.

## Sprint 2 — Prove payment in test mode

Paystack test keys only. Run a tunnel (cloudflared or ngrok) and register it as the
test webhook, then buy through the portal with a test instrument. Or exercise the
paid-to-delivered path with no tunnel at all:

    php artisan paystack:simulate DTR-XXXXXXXX

This posts a correctly-signed test webhook to your own endpoint. It refuses to run
against a live key. Confirm the guards reject a wrong amount and a bad signature (the
PaymentWebhookTest suite already covers these).

## Sprint 3 — Connect them, then one real purchase

With delivery on `http` and Paystack still in test, buy through the portal and watch a
real bundle land. Then switch Paystack to live keys, keep delivery on `http`, and buy
exactly one bundle with your own money and your own number. Smallest possible blast
radius.

## Sprint 4 — Break it on purpose

While the driver is still `mock`, rehearse every failure and confirm the safety net
fires. Set Settings > Orders > Mock outcome and place an order through the portal:

    fail_permanent   the order must auto-refund and SMS immediately
    fail_transient   it must retry, then refund
    soft_fail        provider says no; it must retry, then refund
    processing_then_success  accepts, poller confirms delivered, one SMS
    processing_forever       accepts, never confirms; poll timeout refunds

Watch the order status, the refund, and the SMS. Do not go live until you have seen
the auto-refund work.

## Sprint 5 — The money safety net

Configure the upstream balance endpoint/path/unit/threshold in Settings > Delivery
(primary and, under failover, secondary — both are checked), and set an alert phone
in Settings > Orders. Then schedule (the app already registers these; just run the
scheduler):

    php artisan reconcile              diffs Paystack charges against orders, daily
    php artisan provider:balance       alerts before the float runs dry, hourly

`reconcile` exits non-zero and logs CRITICAL when a charge has no fulfilled order, so
a cron wrapper can page you. `refunds:retry` runs every five minutes: a refund
Paystack could not take is retried with backoff until it lands, the owner is
alerted after repeated failures, and the customer is texted that their refund
is being sorted — a failed refund never sits silent.

Refunds are asynchronous at Paystack too: accept only puts the order in
`refund_pending`. Register the same webhook URL for `refund.processed` /
`refund.failed` (test and live separately); the sweep also polls pending
refunds as a fallback. Only `processed` marks the order refunded — a refund
that fails at the processor alerts you and re-enters the retry sweep
automatically. `/health` and `reconcile` surface pending refunds and fail on
stale ones (`refunds.pending_alert_hours`, default 72). Point your uptime monitor at `/health`, which returns 503
when a paid order has gone undelivered for ten minutes.

## Sprint 6 — Soft launch behind a cap

A handful of real customers, watched. In Settings > Orders:

    Accept new orders    the kill switch; off halts every channel instantly
    Daily order cap      set low so a bug cannot drain the float overnight;
                         counts paid/processing/delivered orders paid today
                         (money at risk), not pending/failed/refunded

Watch delivery success rate, refund rate, and actual margin per network now that cost
prices are in.

## Sprint 7 — Scale and add redundancy

Lift the cap, provision the USSD short code at `/webhooks/ussd`, get a WhatsApp
template approved, open the portal. For resilience, set the driver to `failover` and
configure the secondary provider in Settings > Delivery (same field set, including
its own status endpoint, webhook secret at `/webhooks/delivery/secondary`, and
balance check). Delivery then tries the primary and falls through to the secondary
on an outage or an empty float (402/insufficient-balance), without shopping a
genuinely bad order around and never after the primary has accepted the order. One aggregator's bad hour stops being your
outage.
