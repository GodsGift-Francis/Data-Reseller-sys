#!/usr/bin/env bash
#
# Restore drill: prove a backup actually restores, into a SCRATCH database
# that is dropped afterwards. This must never target the live database —
# the old DEPLOY.md drill piped a dump straight into production, which on a
# non-empty DB errors at best and duplicates at worst.
#
#   ./docker/scripts/restore-drill.sh /var/backups/datari/daily/datari_YYYY-MM-DD_HHMM.sql.gz[.age|.gpg]
#
# Encrypted backups need the private side here, once, for the drill:
# BACKUP_AGE_IDENTITY=/path/to/age-key.txt, or a GPG keyring holding the
# recipient key. Keep that identity off the production box day-to-day;
# bring it for the drill, take it away after.
#
set -euo pipefail
umask 077

# shellcheck source=docker/scripts/_common.sh
source "$(cd "$(dirname "$0")" && pwd)/_common.sh"
datari_load_env
cd "${DATARI_APP_DIR}"

BACKUP_FILE="${1:-}"
[ -n "${BACKUP_FILE}" ] && [ -f "${BACKUP_FILE}" ] \
    || { echo "Usage: $0 <backup.sql.gz[.age|.gpg]>" >&2; exit 1; }

DB_USER="${DB_USERNAME:-datari}"
LIVE_DB="${DB_DATABASE:-datari}"
SCRATCH_DB="${RESTORE_DB:-datari_restore_drill_$(date +%Y%m%d%H%M%S)}"

case "${SCRATCH_DB}" in
    *[!a-zA-Z0-9_]*|"") echo "Invalid scratch database name: ${SCRATCH_DB}" >&2; exit 1 ;;
esac
if [ "${SCRATCH_DB}" = "${LIVE_DB}" ] || [ "${SCRATCH_DB}" = "postgres" ]; then
    echo "REFUSING: restore drill target '${SCRATCH_DB}' is not a scratch database." >&2
    exit 1
fi

TMP_DIR="$(mktemp -d)"
CREATED=0
cleanup() {
    rm -rf "${TMP_DIR}"
    if [ "${CREATED}" = "1" ]; then
        docker compose exec -T db psql -U "${DB_USER}" -d postgres \
            -v ON_ERROR_STOP=1 -c "DROP DATABASE IF EXISTS \"${SCRATCH_DB}\"" >/dev/null \
            && echo "==> Scratch database ${SCRATCH_DB} dropped"
    fi
}
trap cleanup EXIT

PLAIN="${TMP_DIR}/restore.sql.gz"
case "${BACKUP_FILE}" in
    *.age)
        command -v age >/dev/null || { echo "age is required to decrypt ${BACKUP_FILE}" >&2; exit 1; }
        [ -n "${BACKUP_AGE_IDENTITY:-}" ] && [ -f "${BACKUP_AGE_IDENTITY}" ] \
            || { echo "Set BACKUP_AGE_IDENTITY to the age private key file for the drill" >&2; exit 1; }
        age -d -i "${BACKUP_AGE_IDENTITY}" -o "${PLAIN}" "${BACKUP_FILE}"
        ;;
    *.gpg)
        command -v gpg >/dev/null || { echo "gpg is required to decrypt ${BACKUP_FILE}" >&2; exit 1; }
        gpg --batch --yes --decrypt --output "${PLAIN}" "${BACKUP_FILE}"
        ;;
    *.gz)
        cp "${BACKUP_FILE}" "${PLAIN}"
        ;;
    *.sql)
        gzip -c "${BACKUP_FILE}" > "${PLAIN}"
        ;;
    *)
        echo "Unrecognised backup file: ${BACKUP_FILE}" >&2
        exit 1
        ;;
esac

gzip -t "${PLAIN}" || { echo "Backup is corrupt (gzip check failed)" >&2; exit 1; }

echo "==> Creating scratch database ${SCRATCH_DB} (live '${LIVE_DB}' untouched)"
docker compose exec -T db psql -U "${DB_USER}" -d postgres \
    -v ON_ERROR_STOP=1 -c "CREATE DATABASE \"${SCRATCH_DB}\""
CREATED=1

echo "==> Restoring ${BACKUP_FILE}"
gunzip -c "${PLAIN}" | docker compose exec -T db psql \
    -U "${DB_USER}" -d "${SCRATCH_DB}" -v ON_ERROR_STOP=1 >/dev/null

echo "==> Sanity checks"
for table in migrations orders customers products users; do
    count="$(docker compose exec -T db psql -U "${DB_USER}" -d "${SCRATCH_DB}" \
        -At -v ON_ERROR_STOP=1 -c "SELECT count(*) FROM ${table}")"
    echo "  ${table}: ${count} rows"
done

echo "==> Restore drill PASSED for ${BACKUP_FILE}"
