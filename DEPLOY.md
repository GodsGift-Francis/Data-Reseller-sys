# Datari: production deployment

Target: one Ubuntu 24.04 box, 2 vCPU / 4GB. That comfortably runs the whole thing
until you are doing thousands of orders a day.

## The shape of the thing (read this first)

The Git repo is **source only**: it has no `composer.json`/`artisan` at root.
`bootstrap.sh` generates the Laravel 12 skeleton into a target directory and
overlays the Datari source, producing the deployable app. So a server holds two
directories:

    /opt/datari-src    git clone of this repo (source of truth)
    /opt/datari-app    generated app: Docker build context, .env, storage/

Docker, `deploy.sh`, backups and cron all run from `/opt/datari-app`.
`deploy.sh` syncs new source from `/opt/datari-src` on each deploy. Never
re-run `bootstrap.sh` over a live app directory — it deletes the target,
including `.env` and `storage/`.

## Before you touch a server

Deployment is not the risky part. These are:

- [ ] **Delivery is proven.** Settings > Delivery is set to `http`, pointed at your
      reseller, and you have watched one real bundle land on a real phone. Until
      then leave the driver on `mock` and do not take live money.
- [ ] **Cost prices are filled in.** Catalogue > Cost prices. Every bundle needs a
      cost and a provider code. Without costs, every profit figure is wrong. Without
      provider codes, delivery fails permanently and auto-refunds.
- [ ] **Paystack is live**, webhook URL registered as `https://yourdomain/webhooks/paystack`.
- [ ] **Arkesel SMS is configured** and the sender ID is approved.
- [ ] **The owner password is changed** and 2FA is on.

## 1. Server

    sudo apt update && sudo apt upgrade -y
    sudo apt install -y docker.io docker-compose-v2 git ufw fail2ban \
        curl rsync age php8.3-cli php8.3-mbstring php8.3-xml php8.3-curl \
        php8.3-zip php8.3-sqlite3 composer nodejs npm

(PHP/Composer/Node on the host are only for `bootstrap.sh`; the app itself runs
in Docker. Alternatively bootstrap on your workstation and rsync the generated
app to the server.)

    sudo ufw default deny incoming
    sudo ufw allow OpenSSH
    sudo ufw allow 80,443/tcp
    sudo ufw enable

Docker-published ports bypass UFW, which is why `docker-compose.yml` publishes
the web container on **127.0.0.1:8080 only**. Caddy on the host is the sole
public entry; `http://server-ip:8080` must not answer.

    # SSH keys only. Password auth on a box holding customer numbers is negligence.
    sudo sed -i 's/^#\?PasswordAuthentication.*/PasswordAuthentication no/' /etc/ssh/sshd_config
    sudo systemctl restart ssh

## 2. Application

    git clone <your-repo> /opt/datari-src
    cd /opt/datari-src
    bash ./bootstrap.sh /opt/datari-app
    cd /opt/datari-app
    cp .env.production.example .env
    chmod 600 .env

Fill in `.env`. The ones that bite if skipped:

    APP_URL=https://yourdomain
    APP_KEY=            # keep the one bootstrap generated; back it up encrypted, off-box
    OWNER_PASSWORD=     # seeder refuses empty/placeholder in production
    DB_PASSWORD=        # openssl rand -hex 24; compose has no default
    DEPLOY_SECRET=      # openssl rand -hex 24; deploy.sh refuses placeholders
    BACKUP_REMOTE=      # rsync target off this box
    BACKUP_AGE_RECIPIENT=   # age public key; private identity stays off-server

`APP_DEBUG=false`, `SESSION_SECURE_COOKIE=true` and `TRUSTED_PROXIES` (loopback
+ private ranges, covering Caddy -> nginx -> php-fpm) are already set in the
production example. Do not generate APP_KEY inside the container: `.env` is not
mounted there (secrets arrive via `env_file`), so a container-generated key
would vanish on the next recreate and orphan every encrypted Setting.

Then:

    docker compose up -d --build
    docker compose exec app chown -R www-data:www-data storage bootstrap/cache
    docker compose exec app php artisan migrate --force
    docker compose exec app php artisan db:seed --force

No `storage:link` step: the image carries the `public/storage` symlink and the
web container mounts `storage/` read-only so it resolves. The web image also
carries the built Vite/Filament assets — host `public/` is never mounted over it.

First boot with the delivery driver still on `mock` and Paystack **test** keys.
Register the test webhook, buy through the portal, watch it deliver. Only then
work the GO-LIVE.md sequence toward live keys.

## 3. TLS

Caddy in front of the loopback web port. Paystack and Meta will both refuse to
send webhooks to a plain HTTP endpoint, so this is not optional.

    sudo apt install -y caddy
    # /etc/caddy/Caddyfile
    # yourdomain.com {
    #     reverse_proxy 127.0.0.1:8080
    #     header Strict-Transport-Security "max-age=31536000; includeSubDomains"
    # }
    sudo systemctl reload caddy

Caddy sets `X-Forwarded-*`; nginx forwards them to php-fpm; Laravel trusts them
only from loopback/private peers (`TRUSTED_PROXIES`). That chain is what makes
generated URLs https, secure cookies stick, and IP throttles see real clients
instead of bucketing every customer under one address.

## 4. Cron

    crontab -e

    # Nightly backup at 02:00 Accra time
    0 2 * * * cd /opt/datari-app && ./docker/scripts/backup.sh >> /var/log/datari-backup.log 2>&1

The backup takes a Postgres dump, a `storage/app` archive, and `.env`
(APP_KEY) — encrypted with your age/GPG recipient when configured, copied
offsite when `BACKUP_REMOTE` is set. Without a recipient, `.env` is skipped
rather than stored in plaintext, and the script says so loudly. Overlapping
runs are refused with `flock`.

The scheduler and queue workers run inside the `worker` container under Horizon.
Do not also add a `schedule:run` cron on the host or every scheduled campaign sends twice.

## 5. Monitoring

Point an uptime monitor (UptimeRobot, Better Stack, anything) at:

    https://yourdomain/health

It returns 503 `degraded`, not 200, when the database or cache is down, a paid
order has gone undelivered for over ten minutes, a processing order outlives
the async confirmation timeout (`delivery.poll_timeout_minutes`, default 90),
or a refund sits in `refund_pending` past `refunds.pending_alert_hours`
(default 72). The JSON body carries the counts. That is the failure set that
costs money, and why not to use a plain `/up` check.

Horizon dashboard: `https://yourdomain/horizon`. Owner login only, 2FA on.

## 6. Deploying a change

    cd /opt/datari-app
    SRC_DIR=/opt/datari-src ./deploy.sh

It pulls and syncs source (overlay, like bootstrap; `.env`/`storage/` untouched),
builds the new image while the old one serves, takes the site down behind the
`DEPLOY_SECRET` bypass, migrates with the new image, recreates app/worker/web
(the restart is what clears php-fpm opcache), rebuilds caches, brings the site
back up, and fails loudly if `http://127.0.0.1:8080/health` is not green.
Do not walk away from a red deploy. A failed deploy lifts maintenance mode but
may leave a half-deployed tree — the health check is the verdict.

Caveat: sync does not add Composer/npm packages. A change that adds a package
needs a fresh `bootstrap.sh` into a new directory (move `.env` + `storage/`
over) or a manual `composer require` in the generated app.

## Restore drill

Do this once before live money, then monthly. It restores into a **scratch**
database and drops it after; the live database is never the target.

    cd /opt/datari-app
    # encrypted backup: bring the age identity for the drill, remove it after
    BACKUP_AGE_IDENTITY=/path/to/age-key.txt \
      ./docker/scripts/restore-drill.sh /var/backups/datari/daily/datari_YYYY-MM-DD_HHMM.sql.gz.age

It decrypts, checks gzip integrity, restores with `ON_ERROR_STOP`, prints row
counts for migrations/orders/customers/products/users, and drops the scratch
database. A backup you have never restored is a rumour.

## Production checklist

- [ ] `APP_DEBUG=false`, `APP_ENV=production`, `SESSION_SECURE_COOKIE=true`
- [ ] `APP_KEY` backed up encrypted, off-box (Settings secrets depend on it)
- [ ] `DB_PASSWORD` and `DEPLOY_SECRET` are long, random, and only in `.env` (chmod 600)
- [ ] Web port answers on 127.0.0.1:8080 only; public access is Caddy/HTTPS
- [ ] Owner password set before seeding, 2FA enabled at first login
- [ ] Horizon reachable only when logged in as the owner
- [ ] Paystack webhook registered and a test charge verified end to end
- [ ] WhatsApp webhook verified, and at least one template approved by Meta
- [ ] USSD gateway pointed at `/webhooks/ussd`
- [ ] Backups encrypted + offsite (`BACKUP_REMOTE`, age/GPG recipient), cron running
- [ ] Restore drill passed against a scratch database
- [ ] `/health` monitored with alerts to a phone you will hear at night
- [ ] Delivery driver switched from `mock` to `http` **last**, after everything above
