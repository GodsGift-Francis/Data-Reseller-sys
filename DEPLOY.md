# Datari: production deployment

Target: one Ubuntu 24.04 box, 2 vCPU / 4GB. That comfortably runs the whole thing
until you are doing thousands of orders a day.

## The shape of the thing (read this first)

Since B1 (2027-01-02) the **repo root is the deployable Laravel app**:
`composer.json`, `artisan`, `bootstrap/`, `config/`, `public/` are all
committed. Clone it, fill `.env`, `docker compose up`. `bootstrap.sh` is a
retired stub; there is no generated-app step anymore. Built assets
(`public/build`, Filament assets) are not committed — the Docker build and
CI build them.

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
        curl rsync age

(No PHP/Composer/Node needed on the host: the app and its asset build run
in Docker.)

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

    git clone <your-repo> /opt/datari
    cd /opt/datari
    cp .env.production.example .env
    chmod 600 .env

Fill in `.env`. The ones that bite if skipped:

    APP_URL=https://yourdomain
    APP_KEY=base64:...  # echo "base64:$(openssl rand -base64 32)"
    OWNER_PASSWORD=     # seeder refuses empty/placeholder in production
    DB_PASSWORD=        # openssl rand -hex 24; compose has no default
    DEPLOY_SECRET=      # openssl rand -hex 24; deploy.sh refuses placeholders
    BACKUP_REMOTE=      # rsync target off this box
    BACKUP_AGE_RECIPIENT=   # age public key; private identity stays off-server

`APP_DEBUG=false`, `SESSION_SECURE_COOKIE=true` and `TRUSTED_PROXIES` (loopback
+ private ranges, covering Caddy -> nginx -> php-fpm) are already set in the
production example. APP_KEY encrypts the Settings secrets in the database:
back it up encrypted, off-box, and never regenerate it on a live install or
every stored provider credential becomes unreadable. Do not generate it inside
the container either: `.env` is not mounted there (secrets arrive via
`env_file`), so a container-generated key would vanish on the next recreate.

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
    0 2 * * * cd /opt/datari && bash docker/scripts/backup.sh >> /var/log/datari-backup.log 2>&1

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

    cd /opt/datari
    bash deploy.sh

It pulls, builds the new image while the old one serves, takes the site down
behind the `DEPLOY_SECRET` bypass, migrates with the new image, recreates
app/worker/web (the restart is what clears php-fpm opcache), rebuilds caches,
brings the site back up, and fails loudly if `http://127.0.0.1:8080/health`
is not green. Do not walk away from a red deploy. A failed deploy lifts
maintenance mode but may leave a half-deployed tree — the health check is
the verdict.

## Restore drill

Do this once before live money, then monthly. It restores into a **scratch**
database and drops it after; the live database is never the target.

    cd /opt/datari
    # encrypted backup: bring the age identity for the drill, remove it after
    BACKUP_AGE_IDENTITY=/path/to/age-key.txt \
      bash docker/scripts/restore-drill.sh /var/backups/datari/daily/datari_YYYY-MM-DD_HHMM.sql.gz.age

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
