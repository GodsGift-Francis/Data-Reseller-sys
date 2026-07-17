#!/usr/bin/env bash
#
# Zero-surprise deploy. Run from the project root on the server.
#
# The order matters. Migrations run before the new code is live (they are additive,
# so old code tolerates them). Caches are rebuilt before Horizon restarts, or the
# workers pick up the old config and you spend an hour wondering why.
#
set -euo pipefail

echo "==> Maintenance mode (with a secret bypass so you can check it yourself)"
php artisan down --render="errors::503" --secret="${DEPLOY_SECRET:-datari-deploy}" || true

trap 'php artisan up' EXIT

echo "==> Pulling"
git pull --ff-only

echo "==> Dependencies"
composer install --no-dev --optimize-autoloader --no-interaction

echo "==> Migrating"
php artisan migrate --force

echo "==> Building assets"
npm ci && npm run build

echo "==> Rebuilding caches"
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan event:cache
php artisan filament:optimize

echo "==> Restarting workers so they load the new code"
php artisan horizon:terminate

echo "==> Health"
php artisan up
trap - EXIT
sleep 2
curl -fsS http://127.0.0.1/health | tee /dev/stderr | grep -q '"status":"ok"' \
    && echo "==> Deploy OK" \
    || { echo "==> HEALTH CHECK FAILED. Investigate before you walk away."; exit 1; }
