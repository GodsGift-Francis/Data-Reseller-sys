#!/usr/bin/env bash
#
# Datari: create the Laravel 12 skeleton and drop this codebase into it.
#
# Run this ONCE, from the parent directory that contains the datari/ folder
# you downloaded. It leaves you with a working app at ./datari.
#
set -euo pipefail

SRC="$(cd "$(dirname "$0")" && pwd)"
APP_DIR="${1:-datari}"

command -v composer >/dev/null || { echo "composer is required"; exit 1; }
command -v php >/dev/null || { echo "php 8.3+ is required"; exit 1; }

# A previous run may have left a partial skeleton. composer create-project refuses
# to build into a non-empty directory, so clear the generated target first. This only
# ever touches the generated app folder, never your repo.
if [ -e "${APP_DIR}" ]; then
    echo "==> ${APP_DIR}/ already exists; removing it for a clean build"
    rm -rf "${APP_DIR}"
fi

echo "==> Creating Laravel 12 skeleton at ${APP_DIR}"
composer create-project laravel/laravel "${APP_DIR}" "^12.0" --no-interaction

cd "${APP_DIR}"

# pcntl and posix are Unix-only extensions that do not exist on Windows, and Horizon
# requires both. They are only needed to RUN the horizon daemon, never to install or to
# run the app, the web server, tests, or a plain queue worker. So we tell Composer to
# assume they are present. On Windows you use `php artisan queue:work`; on your Linux
# server these extensions are real and `php artisan horizon` works. These two lines make
# every future composer command work on Windows too.
composer config platform.ext-pcntl 8.0.0
composer config platform.ext-posix 8.0.0

echo "==> Installing packages"
composer require \
  filament/filament:"^4.0" \
  spatie/laravel-permission:"^6.0" \
  intervention/image:"^3.0" \
  laravel/scout:"^10.0" \
  livewire/livewire:"^3.0" \
  laravel/horizon:"^5.0" \
  --ignore-platform-req=ext-pcntl \
  --ignore-platform-req=ext-posix \
  --no-interaction

composer require --dev \
  pestphp/pest:"^3.0" \
  pestphp/pest-plugin-laravel:"^3.0" \
  larastan/larastan:"^3.0" \
  laravel/pint:"^1.0" \
  --no-interaction --with-all-dependencies

echo "==> Publishing Spatie permission migration"
php artisan vendor:publish --provider="Spatie\Permission\PermissionServiceProvider" --no-interaction

echo "==> Copying Datari source over the skeleton"
cp -R "${SRC}/app/." app/
cp -R "${SRC}/database/." database/
cp -R "${SRC}/routes/." routes/
cp -R "${SRC}/config/." config/
cp -R "${SRC}/resources/." resources/
mkdir -p public
cp -R "${SRC}/public/." public/
cp -R "${SRC}/docker" .
cp -R "${SRC}/tests/." tests/
# The skeleton's example test requests "/", which needs a compiled Vite manifest and
# would fail a fresh test run. Our suite does not use it.
rm -f tests/Feature/ExampleTest.php tests/Unit/ExampleTest.php
cp -R "${SRC}/.github" .
cp "${SRC}/docker-compose.yml" .
cp "${SRC}/.env.example" .
cp "${SRC}/README.md" .

[ -f .env ] || cp .env.example .env
php artisan key:generate

echo "==> Publishing Horizon"
php artisan horizon:install --no-interaction || php artisan vendor:publish --provider="Laravel\Horizon\HorizonServiceProvider" --no-interaction

echo "==> Autoloading the settings() helper"
php -r '
$c = json_decode(file_get_contents("composer.json"), true);
$files = $c["autoload"]["files"] ?? [];
if (!in_array("app/Support/helpers.php", $files, true)) {
    $files[] = "app/Support/helpers.php";
    $c["autoload"]["files"] = $files;
    file_put_contents("composer.json", json_encode($c, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    echo "  added\n";
}
'
composer dump-autoload --no-interaction

echo "==> Installing bootstrap/app.php (CSRF exclusion for webhooks)"
cp "${SRC}/stubs/bootstrap-app.php" bootstrap/app.php

echo "==> Registering the Filament admin panel"
php -r '
$f = "bootstrap/providers.php";
$s = file_get_contents($f);
if (!str_contains($s, "AdminPanelProvider")) {
    $s = str_replace(
        "return [",
        "return [\n    App\\Providers\\Filament\\AdminPanelProvider::class,",
        $s
    );
    file_put_contents($f, $s);
    echo "  registered\n";
} else { echo "  already registered\n"; }
'

cat <<'NEXT'

==> Done. Next:

  1. Set DB_* in .env (Postgres). Then:
       php artisan migrate
       php artisan db:seed
  2. Serve:
       php artisan serve      # or: docker compose up -d
  3. Log in at /admin with OWNER_EMAIL / OWNER_PASSWORD from .env. Change the password.

  Or with Docker only:
       docker compose up -d --build
       docker compose exec app php artisan migrate --seed

NEXT
