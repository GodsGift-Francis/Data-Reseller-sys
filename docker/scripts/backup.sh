#!/usr/bin/env bash
#
# Nightly Postgres backup with a 14-day window, plus a weekly copy kept for a year.
#
# The orders table is the business. If it goes and there is no backup, you cannot
# tell a customer whether they paid, cannot reconcile with Paystack, and cannot
# prove a refund. This runs from cron on the host, not in the app container.
#
set -euo pipefail

BACKUP_DIR="${BACKUP_DIR:-/var/backups/datari}"
KEEP_DAYS="${KEEP_DAYS:-14}"
STAMP="$(date +%Y-%m-%d_%H%M)"

mkdir -p "${BACKUP_DIR}/daily" "${BACKUP_DIR}/weekly"

FILE="${BACKUP_DIR}/daily/datari_${STAMP}.sql.gz"

docker compose exec -T db pg_dump -U "${DB_USERNAME:-datari}" "${DB_DATABASE:-datari}" | gzip > "${FILE}"

# A backup that has never been read is a rumour. Check it is not an empty file.
if [ ! -s "${FILE}" ] || [ "$(gzip -t "${FILE}" 2>&1)" != "" ]; then
    echo "BACKUP FAILED OR CORRUPT: ${FILE}" >&2
    exit 1
fi

# Sunday's copy is kept for a year.
if [ "$(date +%u)" = "7" ]; then
    cp "${FILE}" "${BACKUP_DIR}/weekly/"
    find "${BACKUP_DIR}/weekly" -name '*.sql.gz' -mtime +365 -delete
fi

find "${BACKUP_DIR}/daily" -name '*.sql.gz' -mtime +"${KEEP_DAYS}" -delete

echo "Backup written: ${FILE} ($(du -h "${FILE}" | cut -f1))"

# Offsite. A backup on the same box as the database is not a backup.
if [ -n "${BACKUP_REMOTE:-}" ]; then
    rsync -az "${FILE}" "${BACKUP_REMOTE}/" && echo "Copied offsite to ${BACKUP_REMOTE}"
fi
