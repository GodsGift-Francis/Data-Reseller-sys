# Datari go-live runbook

The governing rule: never have live money coming in without proven data going out.
Work the sprints in order. Do not skip to a live Paystack key.

Every tool referenced here now exists in the codebase.

## Sprint 0 — Make it run

    ./verify.sh

Pint, PHPStan, a fresh migration, and the full test suite in one command. It must be
green before anything else. The code was written without a runtime, so this is where
the first real problems surface.

## Sprint 1 — Prove delivery, no money involved

1. Choose an upstream: Xpresportal, 1Get, or Hubnet are the common Ghanaian reseller
   APIs; Hubtel and Africa's Talking are enterprise alternatives. Get their API docs.
2. In Settings > Delivery, set the driver to `http` and fill the endpoint, auth, and
   field mapping. Leave Paystack alone.
3. On Catalogue > Cost prices, set every bundle's cost and `provider_code`.
4. Preview the request without sending anything:

       php artisan delivery:test MTN-1GB-30D 0244123456 --dry

   Fix the field mapping in Settings until the printed body matches what the provider
   expects.
5. Send one real bundle to your own phone:

       php artisan delivery:test MTN-1GB-30D 0244123456 --live

When it lands, Sprint 1 is done.

## Sprint 2 — Prove payment in test mode

Paystack test keys only. Run a tunnel (cloudflared or ngrok) and register it as the
test webhook, then buy through the portal with a test instrument. Or exercise the
paid-to-delivered path with no tunnel at all:

    php artisan paystack:simulate SDG-XXXXXXXX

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

Watch the order status, the refund, and the SMS. Do not go live until you have seen
the auto-refund work.

## Sprint 5 — The money safety net

Configure the upstream balance endpoint in Settings > Delivery, and set an alert phone
in Settings > Orders. Then schedule (the app already registers these; just run the
scheduler):

    php artisan reconcile              diffs Paystack charges against orders, daily
    php artisan provider:balance       alerts before the float runs dry, hourly

`reconcile` exits non-zero and logs CRITICAL when a charge has no fulfilled order, so
a cron wrapper can page you. Point your uptime monitor at `/health`, which returns 503
when a paid order has gone undelivered for ten minutes.

## Sprint 6 — Soft launch behind a cap

A handful of real customers, watched. In Settings > Orders:

    Accept new orders    the kill switch; off halts every channel instantly
    Daily order cap      set low so a bug cannot drain the float overnight

Watch delivery success rate, refund rate, and actual margin per network now that cost
prices are in.

## Sprint 7 — Scale and add redundancy

Lift the cap, provision the USSD short code at `/webhooks/ussd`, get a WhatsApp
template approved, open the portal. For resilience, set the driver to `failover` and
configure a second provider under the `delivery.secondary.*` settings keys. Delivery
then tries the primary and falls through to the secondary on an outage, without
shopping a genuinely bad order around. One aggregator's bad hour stops being your
outage.
