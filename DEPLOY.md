# Datari: production deployment

Target: one Ubuntu 24.04 box, 2 vCPU / 4GB. That comfortably runs the whole thing
until you are doing thousands of orders a day.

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
    sudo apt install -y docker.io docker-compose-v2 git ufw fail2ban

    sudo ufw default deny incoming
    sudo ufw allow OpenSSH
    sudo ufw allow 80,443/tcp
    sudo ufw enable

    # SSH keys only. Password auth on a box holding customer numbers is negligence.
    sudo sed -i 's/^#\?PasswordAuthentication.*/PasswordAuthentication no/' /etc/ssh/sshd_config
    sudo systemctl restart ssh

## 2. Application

    git clone <your-repo> /opt/datari
    cd /opt/datari
    cp .env.example .env

Set in `.env`:

    APP_ENV=production
    APP_DEBUG=false          # debug on in production leaks your database credentials on any error
    APP_URL=https://yourdomain
    DB_PASSWORD=<something long and random>

Then:

    docker compose up -d --build
    docker compose exec app php artisan key:generate
    docker compose exec app php artisan migrate --force
    docker compose exec app php artisan db:seed --force
    docker compose exec app php artisan storage:link

## 3. TLS

Caddy or Certbot in front of the `web` container on 8080. Paystack and Meta will
both refuse to send webhooks to a plain HTTP endpoint, so this is not optional.

    sudo apt install -y caddy
    # /etc/caddy/Caddyfile
    # yourdomain.com {
    #     reverse_proxy 127.0.0.1:8080
    # }
    sudo systemctl reload caddy

## 4. Cron

    crontab -e

    # Nightly backup at 02:00 Accra time
    0 2 * * * cd /opt/datari && ./docker/scripts/backup.sh >> /var/log/datari-backup.log 2>&1

The scheduler and queue workers run inside the `worker` container under Horizon.
Do not also add a `schedule:run` cron on the host or every scheduled campaign sends twice.

## 5. Monitoring

Point an uptime monitor (UptimeRobot, Better Stack, anything) at:

    https://yourdomain/health

It returns 503, not 200, when the database is down, Redis is down, **or a paid order
has gone undelivered for over ten minutes**. That last one is the one that costs you
money and reputation, and it is the reason not to use a plain `/up` check.

Horizon dashboard: `https://yourdomain/horizon`. Owner login only.

## 6. Deploying a change

    ./deploy.sh

It takes the site down behind a bypass secret, migrates, rebuilds every cache,
restarts Horizon so workers load the new code, brings it back up, and then fails
loudly if `/health` is not green. Do not walk away from a red deploy.

## Restore drill

Do this once, now, on a throwaway box. A backup you have never restored is a rumour.

    gunzip -c /var/backups/datari/daily/datari_YYYY-MM-DD_HHMM.sql.gz \
      | docker compose exec -T db psql -U datari datari

## Production checklist

- [ ] `APP_DEBUG=false` and `APP_ENV=production`
- [ ] `php artisan config:cache route:cache view:cache event:cache` (deploy.sh does this)
- [ ] Owner password changed, 2FA enabled
- [ ] Horizon reachable only when logged in as the owner
- [ ] Paystack webhook registered and a test charge verified end to end
- [ ] WhatsApp webhook verified, and at least one template approved by Meta
- [ ] USSD gateway pointed at `/webhooks/ussd`
- [ ] Backups running, and one restore actually performed
- [ ] `/health` monitored with alerts to a phone you will hear at night
- [ ] Delivery driver switched from `mock` to `http` **last**, after everything above
