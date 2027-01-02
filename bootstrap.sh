#!/usr/bin/env bash
#
# RETIRED 2027-01-02 (B1): the repo root IS the deployable Laravel app now.
# This script used to generate a skeleton and overlay Datari source into it;
# that generated app is committed, so there is nothing to bootstrap.
#
#   git clone <repo> && cd Data-Reseller-sys
#   composer install && npm ci && npm run build
#   cp .env.example .env && php artisan key:generate
#   touch database/database.sqlite && php artisan migrate --seed
#   php artisan serve
#
# Production: see DEPLOY.md (clone -> .env.production.example -> compose up).
#
echo "bootstrap.sh is retired: this repo is the app. See README.md Setup / DEPLOY.md." >&2
exit 1
