# Datari go-live runbook

The release gate is simple: do not accept customer money until a successful test payment, supplier delivery, order reconciliation and refund path have been demonstrated on the same hosted build.

## 1. Local configuration and catalog

1. Keep delivery.driver on mock while preparing credentials. The order service fails closed for Mock and unverified HTTP.
2. Open owner Settings → Data Site Builder API, select Test sandbox, and save an rd_test_ key in the encrypted Sandbox field.
3. Open Settings → Payments and save a Paystack test secret. The test payment key and supplier key must both be test mode.
4. Run php artisan integrations:check --json. It checks configuration only; it does not validate remote credentials or approve launch.
5. Confirm the catalog map has 27 active, costed, mapped bundles. MTN 40 GB, MTN 50 GB and AirtelTigo 8 GB stay disabled until availability and margin are corrected.
6. Run php artisan datasitebuilder:catalog for a read-only catalogue check. Never use the live key for purchase drills.

## 2. Supplier sandbox and payment proof

1. Enable Data Site Builder with its test key and leave ordering closed unless a sandbox checkout is specifically being exercised.
2. Verify the exact purchase body and test outcomes (completed, failed, waiting and refunded) using the supplier's documented test numbers.
3. Verify pending orders reconcile by supplier reference, and an ambiguous submission is found by the caller reference without a second purchase POST.
4. Run Paystack test checkout and verify amount, currency, reference, callback and webhook behavior. Check confirmed supplier failures issue one Paystack refund and SMS; unresolved states must remain processing.
5. The host must run its queue worker on delivery and the once-per-minute Laravel scheduler. Verify restart persistence, callback HTTPS reachability and health status.

## 3. Datari is the primary Paystack integration; Payhip is deferred

Datari is the primary Paystack payment and webhook integration for this launch. Payhip is outside the core build and deferred as an optional pilot/alternative until Datari is complete and launch-ready; it will not drive Datari checkout or fulfillment or delay the first launch. Keep the existing Payhip Live webhook in place while Datari is being built and tested: the Datari hosted endpoint is not deployed yet, so changing the single dashboard URL now would interrupt the existing route without giving Datari a working destination.

After Datari passes hosted Test-mode payment, webhook/callback, supplier delivery, reconciliation and refund checks, the release has no known launch-blocking defects, and the owner accepts the launch checklist, make Datari the primary Live destination. First request/confirm access to Paystack's multi-endpoint pilot; if enabled, add a distinct Datari endpoint and leave Payhip as a separate deferred endpoint only if it still needs to receive events. If pilot access is not available, schedule a controlled single-URL cutover to Datari with a recorded rollback and confirm Payhip's use of the old route has ended. Never overwrite the live webhook before the Datari HTTPS endpoint returns the expected signed-event acknowledgement. Datari already passes a transaction-specific callback URL during initialization and verifies transactions server-side. Consider Payhip as an optional separate pilot only after the Datari core is stable; it is not a prerequisite for the Datari launch.

## 4. Prepare Botkeep release

1. Build the reviewed release from the current source, excluding `.env`, keys, local database, logs, sessions, dependency directories and repository metadata. Preserve the host's private `APP_KEY` file and existing database; take a completed backup and retain an independent copy first.
2. Use the authenticated account's PHP managed-runtime update workflow. Botkeep's general hosting guide lists PHP and blank/GitHub/ZIP source options, while its dedicated ZIP guide lists Node.js and Python prerequisites. Confirm the account's PHP workflow accepts this Laravel project before choosing an upload path.
3. Deploy the release and run migrations. Apply the product mapping migration, then seed/update products if the hosted database is empty. Keep order acceptance off during this step. Preserve the existing owner and server-specific configuration.
4. Confirm `/health`, the public bundle list, owner sign-in, static assets, PHP runtime/version, queue worker, scheduler and persistent storage. The current Botkeep build returns an empty public catalog, so verify the release hash and hosted product count after deployment.
5. Save production credentials only in the host's private settings or encrypted owner settings; never put them in the ZIP, public directory, Git history or chat. Confirm the assigned memory, CPU and storage limits from the account panel.
6. Obtain written confirmation from Botkeep that running the paid mobile-data retail service is permitted under the account's Terms before enabling customer sales.

## 5. Controlled live activation

Only after the test gates pass: switch the supplier to Live with the rd_live_ key, set Paystack to Live with the sk_live_ secret, confirm the supplier wallet float and settlement account, enable only bundles whose current cost leaves margin after fees, set a low daily cap, and keep the kill switch accessible. The owner should perform the first real charge and delivery on their own number while monitoring the order and supplier status.

Do not let unattended setup send a live charge, live supplier purchase, refund, or wallet funding transaction. If the provider status is unknown, reconcile first; never resubmit.
