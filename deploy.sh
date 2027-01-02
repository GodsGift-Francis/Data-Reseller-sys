#!/usr/bin/env bash
#
# Datari deploy. Run from the repo root on the server (/opt/datari) — since
# B1 (2027-01-02) the repo IS the deployable Laravel app. See DEPLOY.md.
#
#   bash deploy.sh            # git pull, then deploy
#   SKIP_PULL=1 bash deploy.sh
#
# Order matters: build the new image while the old one still serves, then
# maintenance mode, migrate with the new image, recreate app/worker/web
# (that restart is what clears php-fpm opcache — validate_timestamps=0 means
# old bytecode otherwise stays hot), rebuild caches, come back up, and fail
# loudly if /health is not green.
#
set -euo pipefail

APP_DIR="$(cd "$(dirname "$0")" && pwd)"
cd "${APP_DIR}"

HEALTH_URL="${HEALTH_URL:-http://127.0.0.1:8080/health}"

fail() { echo "==> DEPLOY ABORTED: $*" >&2; exit 1; }

[ -f .env ] || fail "no .env in ${APP_DIR} (copy .env.production.example and fill it)"
command -v docker >/dev/null || fail "docker is required"
docker compose version >/dev/null 2>&1 || fail "docker compose v2 is required"
command -v curl >/dev/null || fail "curl is required for the health check"
command -v flock >/dev/null || fail "flock is required (util-linux)"

# One deploy at a time. Two interleaved deploys corrupt each other's caches.
exec 9>"${APP_DIR}/.deploy.lock"
flock -n 9 || fail "another deploy is already running"

# Read a key from the environment first, then .env, without sourcing .env
# (sourcing would execute it, and cron/deploy shells differ anyway).
env_value() {
    local key="$1" value="${!1:-}"
    if [ -z "${value}" ]; then
        value="$(grep -E "^${key}=" .env | tail -n 1 | cut -d= -f2- || true)"
        value="${value%\"}"; value="${value#\"}"
        value="${value%\'}"; value="${value#\'}"
    fi
    printf '%s' "${value}"
}

APP_ENV_VALUE="$(env_value APP_ENV)"
APP_DEBUG_VALUE="$(env_value APP_DEBUG)"
DEPLOY_SECRET_VALUE="$(env_value DEPLOY_SECRET)"

# No default maintenance bypass secret. A known secret in a public repo is
# a public bypass.
case "${DEPLOY_SECRET_VALUE}" in
    ""|datari-deploy|change-this|change-me-now|secret)
        fail "set DEPLOY_SECRET in .env to a random value (openssl rand -hex 24)" ;;
esac

if [ "${APP_ENV_VALUE}" = "production" ]; then
    case "$(printf '%s' "${APP_DEBUG_VALUE}" | tr '[:upper:]' '[:lower:]')" in
        true|1|yes|on) fail "APP_DEBUG is on in production; set APP_DEBUG=false" ;;
    esac
    [ -n "$(env_value APP_KEY)" ] || fail "APP_KEY is empty; generate it on the host before deploying"
    [ -n "$(env_value DB_PASSWORD)" ] || fail "DB_PASSWORD is empty"
fi

if [ "${SKIP_PULL:-0}" != "1" ]; then
    git rev-parse --git-dir >/dev/null 2>&1 || fail "not a git checkout; set SKIP_PULL=1 to deploy as-is"
    echo "==> Pulling"
    git pull --ff-only
fi

echo "==> Building images (old containers keep serving)"
docker compose build app worker web

echo "==> Ensuring database and Redis are up"
docker compose up -d --wait db redis

MAINTENANCE=0
bring_back_up() {
    if [ "${MAINTENANCE}" = "1" ]; then
        docker compose exec -T app php artisan up >/dev/null 2>&1 \
            || docker compose run --rm -T app php artisan up >/dev/null 2>&1 \
            || echo "==> WARNING: could not lift maintenance mode; run: docker compose exec app php artisan up" >&2
    fi
}
# A failed deploy must not leave the site down — but it may leave it
# half-deployed, which is why the health check below still gates success.
trap 'bring_back_up' EXIT

if docker compose ps --status running --services 2>/dev/null | grep -qx app; then
    echo "==> Maintenance mode (bypass: visit /<DEPLOY_SECRET> once)"
    docker compose exec -T app php artisan down --render="errors::503" \
        --secret="${DEPLOY_SECRET_VALUE}" || true
    MAINTENANCE=1
fi

echo "==> Migrating with the new image"
docker compose run --rm -T app php artisan migrate --force

echo "==> Recreating app/worker/web (fresh php-fpm opcache, fresh Horizon)"
docker compose up -d app worker web

echo "==> Fixing storage ownership and rebuilding caches"
docker compose exec -T app chown -R www-data:www-data storage bootstrap/cache
docker compose exec -T app php artisan config:cache
docker compose exec -T app php artisan route:cache
docker compose exec -T app php artisan view:cache
docker compose exec -T app php artisan event:cache
docker compose exec -T app php artisan filament:optimize
docker compose exec -T worker php artisan config:cache
docker compose exec -T worker php artisan route:cache
docker compose exec -T worker php artisan event:cache

echo "==> Lifting maintenance mode"
bring_back_up
MAINTENANCE=0
trap - EXIT

echo "==> Health check ${HEALTH_URL}"
for attempt in $(seq 1 30); do
    if body="$(curl -fsS --max-time 5 "${HEALTH_URL}" 2>/dev/null)" \
        && printf '%s' "${body}" | grep -q '"status":"ok"'; then
        echo "  ${body}"
        echo "==> Deploy OK"
        exit 0
    fi
    sleep 2
done

echo "==> HEALTH CHECK FAILED after 30 attempts. Investigate before you walk away." >&2
curl -sS --max-time 5 "${HEALTH_URL}" >&2 || true
echo >&2
exit 1
