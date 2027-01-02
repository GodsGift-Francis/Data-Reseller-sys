# Shared helpers for backup.sh / restore-drill.sh. Sourced, not executed.
# shellcheck shell=bash

# Generated app root: docker/scripts/ lives two levels below it.
DATARI_APP_DIR="${APP_DIR:-$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)}"
DATARI_ENV_FILE="${ENV_FILE:-${DATARI_APP_DIR}/.env}"

# Load whitelisted keys from .env without sourcing it. Cron does not load
# .env, and sourcing would execute whatever is in the file. Values already
# in the environment win.
datari_load_env() {
    local key line value
    [ -f "${DATARI_ENV_FILE}" ] || return 0
    for key in APP_ENV DB_USERNAME DB_DATABASE BACKUP_DIR KEEP_DAYS \
               BACKUP_REMOTE BACKUP_AGE_RECIPIENT BACKUP_GPG_RECIPIENT \
               BACKUP_AGE_IDENTITY BACKUP_ALLOW_PLAINTEXT_ENV BACKUP_STORAGE; do
        if [ -z "${!key:-}" ]; then
            line="$(grep -E "^${key}=" "${DATARI_ENV_FILE}" | tail -n 1 || true)"
            if [ -n "${line}" ]; then
                value="${line#*=}"
                value="${value%\"}"; value="${value#\"}"
                value="${value%\'}"; value="${value#\'}"
                printf -v "${key}" '%s' "${value}"
                export "${key}"
            fi
        fi
    done
}
