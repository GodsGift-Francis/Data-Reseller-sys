#!/usr/bin/env bash
#
# Sprint 0 gate. Nothing downstream is real until this is green.
# Run it on a real box with PHP 8.3+ and the dependencies installed.
#
set -euo pipefail

echo "==> Lint (Pint)"
vendor/bin/pint --test

echo "==> Static analysis (PHPStan)"
vendor/bin/phpstan analyse --no-progress

echo "==> Migrations apply cleanly against a scratch database"
php artisan migrate:fresh --seed --env=testing --force >/dev/null && echo "  ok"

echo "==> Tests"
php artisan test

echo ""
echo "==> ALL GREEN. The code runs. You may start Sprint 1."
