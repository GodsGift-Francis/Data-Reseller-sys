#!/usr/bin/env bash
#
# Sprint 0 gate. Nothing downstream is real until this is green.
# Run it inside the bootstrapped app with PHP 8.3+ and dependencies installed.
#
set -euo pipefail

echo "==> Lint (Pint)"
vendor/bin/pint --test

echo "==> Static analysis (PHPStan)"
vendor/bin/phpstan analyse --no-progress

echo "==> Migrations apply cleanly against a scratch database"
# A throwaway SQLite file, never the configured database: with no .env.testing
# present, --env=testing would fall back to .env and migrate:fresh the real DB.
SCRATCH_DB="$(mktemp -t datari-verify-XXXXXX.sqlite)"
trap 'rm -f "${SCRATCH_DB}"' EXIT
DB_CONNECTION=sqlite DB_DATABASE="${SCRATCH_DB}" CACHE_STORE=array QUEUE_CONNECTION=sync \
  php artisan migrate:fresh --seed --force >/dev/null && echo "  ok"

echo "==> Tests"
php artisan test

echo ""
echo "==> ALL GREEN. The code runs. You may start Sprint 1."
