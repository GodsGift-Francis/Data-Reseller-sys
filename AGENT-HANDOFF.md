# Datari project handoff

## Start here

Datari is a Ghana data-bundle retail storefront with an owner-operated workflow. The deployment branch is `datari-ethiodeploy-clean`. The hosted storefront is https://data-reseller-sys.ethiodeploy.app/ . GitHub `main` contains a separate frontend experiment and is not the deployment branch. Review changes before integrating it.

Read `README.md`, `GO-LIVE.md`, `docs/supplier-launch-status.md`, and the current branch history. The deployed frontend was verified at commit `9b5600e`. The deployment branch may be newer because documentation and automated tests also trigger builds. Check the host's actual deployed commit.

## Current state

- Storefront browsing, bundle search, selection, review and order tracking are implemented.
- Frontend production build passed locally. Hosted search and selection were checked.
- Isolated checkout and Data Site Builder simulations passed in [GitHub Actions](https://github.com/GodsGift-Francis/Data-Reseller-sys/actions/runs/53264863069).
- Paystack dashboard was switched to Test view. This does not change Datari's hosted configuration.
- Hosted end-to-end payment and supplier delivery have not been verified. The storefront currently reports online ordering unavailable.
- Live sales remain closed. No real charges or supplier purchases were made during validation.

## Remaining milestones

1. Confirm the latest hosted deployment and run the automated checkout and supplier simulations on its commit. Record the result.
2. Have the owner prepare the hosted Paystack and supplier test environments privately. Confirm test-mode readiness before any hosted purchase exercise.
3. Exercise a hosted test checkout with Paystack's [official Ghana test details](https://paystack.com/docs/v2/gh/developer-tools/integration/test-payments). Confirm order amount, reference and recorded payment status.
4. Verify simulated supplier completion, pending status and failed delivery using the supplier's documented test workflow. Confirm tracking and reconciliation results. Avoid duplicate submissions.
5. Record test outcomes and outstanding defects in this repository. Resolve failures and repeat the relevant tests.
6. Review `GO-LIVE.md` with the owner. Open live sales only after hosted test evidence and explicit owner approval. The owner handles the first real purchase.

## Useful checks

- `npm ci` followed by `npm run build` builds frontend assets.
- With the PHP and Composer dependencies installed, run `php artisan test --filter=PortalPurchaseFlowTest` and `php artisan test --filter=DataSiteBuilderProviderTest` in an isolated test environment.
- `.github/workflows/checkout-tests.yml` runs both test groups on pushes to the deployment branch.
- Never commit local environment files, credentials, database files or customer records. The workflow uses a disposable test application key.

## Open handoff items

Hosted test configuration and end-to-end evidence are outstanding. Support contact details were unavailable in the last hosted storefront check. Confirm customer support information and the active catalog before launch. Keep unrelated untracked files out of commits until their owner and contents are understood.
