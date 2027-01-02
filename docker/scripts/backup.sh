#!/usr/bin/env bash
#
# Nightly backup: Postgres dump + storage/app uploads + .env (APP_KEY),
# 14-day daily window, Sunday copy kept a year, optional offsite rsync.
#
# The orders table is the business, and Settings secrets are encrypted with
# APP_KEY — a DB restore without the matching .env cannot read provider
# credentials. So .env is backed up too, but only encrypted (age or GPG
# recipient in .env: BACKUP_AGE_RECIPIENT / BACKUP_GPG_RECIPIENT). The DB
# dump and storage archive are encrypted the same way when a recipient is
# set; without one they stay plaintext on this box with a loud warning, and
# .env is skipped rather than copied in the clear.
#
# Runs from cron on the host, from any cwd. Overlapping runs are refused.
#
set -euo pipefail
umask 077

# shellcheck source=docker/scripts/_common.sh
source "$(cd "$(dirname "$0")" && pwd)/_common.sh"
datari_load_env
cd "${DATARI_APP_DIR}"

BACKUP_DIR="${BACKUP_DIR:-/var/backups/datari}"
KEEP_DAYS="${KEEP_DAYS:-14}"
STAMP="$(date +%Y-%m-%d_%H%M)"

mkdir -p "${BACKUP_DIR}/daily" "${BACKUP_DIR}/weekly"
chmod 700 "${BACKUP_DIR}" "${BACKUP_DIR}/daily" "${BACKUP_DIR}/weekly"

command -v flock >/dev/null || { echo "flock is required (util-linux)" >&2; exit 1; }
exec 9>"${BACKUP_DIR}/.backup.lock"
flock -n 9 || { echo "Another backup is already running; skipping." >&2; exit 1; }

TMP_DIR="$(mktemp -d)"
trap 'rm -rf "${TMP_DIR}"' EXIT

# encrypt_file <plain> <final-basename> -> echoes final path in daily/
# With no recipient configured the file is moved as-is.
encrypt_file() {
    local plain="$1" base="$2" final
    if [ -n "${BACKUP_AGE_RECIPIENT:-}" ]; then
        command -v age >/dev/null || { echo "BACKUP_AGE_RECIPIENT set but age is not installed" >&2; exit 1; }
        final="${BACKUP_DIR}/daily/${base}.age"
        age -r "${BACKUP_AGE_RECIPIENT}" -o "${final}" "${plain}"
    elif [ -n "${BACKUP_GPG_RECIPIENT:-}" ]; then
        command -v gpg >/dev/null || { echo "BACKUP_GPG_RECIPIENT set but gpg is not installed" >&2; exit 1; }
        final="${BACKUP_DIR}/daily/${base}.gpg"
        gpg --batch --yes --trust-model always --encrypt \
            --recipient "${BACKUP_GPG_RECIPIENT}" --output "${final}" "${plain}"
    else
        final="${BACKUP_DIR}/daily/${base}"
        cp "${plain}" "${final}"
    fi
    chmod 600 "${final}"
    printf '%s' "${final}"
}

FINALS=()

echo "==> Dumping database ${DB_DATABASE:-datari}"
docker compose exec -T db pg_dump -U "${DB_USERNAME:-datari}" "${DB_DATABASE:-datari}" \
    | gzip > "${TMP_DIR}/db.sql.gz"

# A backup that has never been read is a rumour.
if [ ! -s "${TMP_DIR}/db.sql.gz" ] || ! gzip -t "${TMP_DIR}/db.sql.gz" 2>/dev/null; then
    echo "BACKUP FAILED OR CORRUPT: database dump" >&2
    exit 1
fi
FINALS+=("$(encrypt_file "${TMP_DIR}/db.sql.gz" "datari_${STAMP}.sql.gz")")

if [ "${BACKUP_STORAGE:-1}" != "0" ] && [ -d storage/app ]; then
    echo "==> Archiving storage/app (uploads, banners)"
    tar -czf "${TMP_DIR}/storage.tar.gz" -C storage app
    gzip -t "${TMP_DIR}/storage.tar.gz"
    FINALS+=("$(encrypt_file "${TMP_DIR}/storage.tar.gz" "datari_${STAMP}-storage.tar.gz")")
fi

# .env carries APP_KEY and every provider secret: encrypted or not at all.
if [ -f "${DATARI_ENV_FILE}" ]; then
    if [ -n "${BACKUP_AGE_RECIPIENT:-}" ] || [ -n "${BACKUP_GPG_RECIPIENT:-}" ]; then
        echo "==> Backing up .env (encrypted)"
        FINALS+=("$(encrypt_file "${DATARI_ENV_FILE}" "datari_${STAMP}.env")")
    elif [ "${BACKUP_ALLOW_PLAINTEXT_ENV:-0}" = "1" ]; then
        echo "==> WARNING: backing up .env in PLAINTEXT (BACKUP_ALLOW_PLAINTEXT_ENV=1)" >&2
        FINALS+=("$(encrypt_file "${DATARI_ENV_FILE}" "datari_${STAMP}.env")")
    else
        echo "==> WARNING: .env NOT backed up — set BACKUP_AGE_RECIPIENT or" >&2
        echo "    BACKUP_GPG_RECIPIENT so APP_KEY is stored encrypted, off-box." >&2
    fi
fi

if [ -z "${BACKUP_AGE_RECIPIENT:-}" ] && [ -z "${BACKUP_GPG_RECIPIENT:-}" ]; then
    echo "==> WARNING: backups are unencrypted SQL dumps of customer data." >&2
fi
if [ "${APP_ENV:-}" = "production" ] && [ -z "${BACKUP_REMOTE:-}" ]; then
    echo "==> WARNING: BACKUP_REMOTE is unset in production. A backup on the" >&2
    echo "    same box as the database is not a backup." >&2
fi

# Sunday's copies are kept for a year.
if [ "$(date +%u)" = "7" ]; then
    for file in "${FINALS[@]}"; do
        cp "${file}" "${BACKUP_DIR}/weekly/"
    done
    find "${BACKUP_DIR}/weekly" -name 'datari_*' -mtime +365 -delete
fi

find "${BACKUP_DIR}/daily" -name 'datari_*' -mtime +"${KEEP_DAYS}" -delete

for file in "${FINALS[@]}"; do
    echo "Backup written: ${file} ($(du -h "${file}" | cut -f1))"
done

if [ -n "${BACKUP_REMOTE:-}" ]; then
    rsync -az "${FINALS[@]}" "${BACKUP_REMOTE}/" \
        && echo "Copied offsite to ${BACKUP_REMOTE}"
fi
