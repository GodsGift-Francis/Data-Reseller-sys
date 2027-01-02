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
cp "${SRC}/.dockerignore" .
cp "${SRC}/.env.example" .
cp "${SRC}/.env.production.example" .
cp "${SRC}/README.md" .
cp "${SRC}/DEPLOY.md" .
cp "${SRC}/deploy.sh" .
cp "${SRC}/verify.sh" .
cp "${SRC}/phpstan.neon" .
chmod +x verify.sh deploy.sh docker/scripts/backup.sh docker/scripts/restore-drill.sh

[ -f .env ] || cp .env.example .env
php artisan key:generate

# The skeleton .env has none of the Datari keys (owner account, business numbers,
# Paystack/WhatsApp placeholders). Append any that are missing, with local-safe
# defaults only -- real secrets are set by hand, never by this script.
php -r '
$env = file_get_contents(".env");
$defaults = [
    "BUSINESS_USSD" => "\"*415*13*1226#\"",
    "BUSINESS_WHATSAPP" => "\"+233537054673\"",
    "OWNER_NAME" => "\"Datari Owner\"",
    "OWNER_EMAIL" => "owner@datari.app",
    "OWNER_PASSWORD" => "change-me-now",
    "PAYSTACK_SECRET_KEY" => "",
    "PAYSTACK_PUBLIC_KEY" => "",
    "WHATSAPP_PHONE_NUMBER_ID" => "",
    "WHATSAPP_ACCESS_TOKEN" => "",
    "WHATSAPP_VERIFY_TOKEN" => "",
    "ANTHROPIC_API_KEY" => "",
    "ARKESEL_API_KEY" => "",
    "ARKESEL_SENDER_ID" => "Datari",
    "N8N_WEBHOOK_URL" => "",
    "DEPLOY_SECRET" => "",
    "TRUSTED_PROXIES" => "",
    "SESSION_SECURE_COOKIE" => "false",
    "FILESYSTEM_DISK" => "public",
    "REDIS_MAXMEMORY" => "512mb",
    "BACKUP_REMOTE" => "",
    "BACKUP_AGE_RECIPIENT" => "",
    "BACKUP_GPG_RECIPIENT" => "",
];
$added = [];
foreach ($defaults as $key => $value) {
    if (!preg_match("/^" . $key . "=/m", $env)) {
        $added[] = $key . "=" . $value;
    }
}
if ($added) {
    file_put_contents(".env", rtrim($env) . "\n\n# Datari (added by bootstrap.sh)\n" . implode("\n", $added) . "\n");
    echo "  added " . count($added) . " Datari keys to .env\n";
}
'

# The skeleton defaults FILESYSTEM_DISK=local (private); banners are served
# from the public disk. Flip it unless the operator already chose a disk.
php -r '
$env = file_get_contents(".env");
$env = preg_replace("/^FILESYSTEM_DISK=local$/m", "FILESYSTEM_DISK=public", $env);
file_put_contents(".env", $env);
'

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

# The provider registration above writes fully-qualified class names; normalise
# the generated file so the Sprint 0 Pint gate passes on a fresh bootstrap.
vendor/bin/pint bootstrap/providers.php >/dev/null 2>&1 || true

echo "==> Building frontend assets"
# The portal layout uses @vite; without a build the home page 500s on the
# missing Vite manifest. Skip with a warning when Node is unavailable.
if command -v npm >/dev/null; then
    npm install --no-audit --no-fund >/dev/null 2>&1 && npm run build >/dev/null 2>&1 \
        && echo "  assets built" \
        || echo "  WARNING: asset build failed; run 'npm install && npm run build' before serving"
else
    echo "  WARNING: npm not found; run 'npm install && npm run build' before serving, or the portal will 500"
fi

cat <<'NEXT'

==> Done. Next:

  1. Set DB_* in .env (Postgres). Then:
       php artisan migrate
       php artisan db:seed
  2. Serve:
       php artisan serve      # or: docker compose up -d
  3. Log in at /admin with OWNER_EMAIL / OWNER_PASSWORD from .env. Change the password.

  Or with Docker (see DEPLOY.md; production starts from .env.production.example):
       # set DB_PASSWORD and DEPLOY_SECRET in .env first — compose has no defaults
       docker compose up -d --build
       docker compose exec app php artisan migrate --seed
       # web is published on 127.0.0.1:8080 only; put Caddy in front for TLS

NEXT
