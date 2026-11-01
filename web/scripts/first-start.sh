#!/usr/bin/env bash
# First start of the stack in one command (C2-21, US-005).
#
#   scripts/first-start.sh
#
# 1. Creates .env from .env.example when there is none.
# 2. Generates the secrets once (JWT, encryption key, audit and key encryption
#    keyrings, MySQL passwords) when .env holds none of them; an existing
#    secret is never replaced, so a second run changes nothing.
# 3. Stops while ADMIN_EMAIL or ADMIN_PASSWORD is empty: the first
#    administrator is created at the first start and nowhere else.
# 4. Builds the image, starts the stack and waits until the application is
#    healthy. On failure the log of the application is printed.
#
# Exit code 0 when the application answers, 1 when it does not start, 2 when
# .env must be completed by hand.

set -euo pipefail
cd "$(dirname "$(readlink -f "$0")")/.."

TIMEOUT="${FIRST_START_TIMEOUT:-600}"
SECRETS=(JWT_TOKEN APP_ENCRYPTION_KEY AUDIT_LOG_HMAC_KEYS BYOK_KEK_KEYRING DB_PASSWORD MYSQL_ROOT_PASSWORD)

log() {
    printf '%s first-start: %s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$*" >&2
}

compose() {
    docker compose "$@"
}

# Last value of a variable in .env, without surrounding quotes; empty when
# unset. An empty keyring, {} as in .env.example, counts as unset.
value() {
    sed -n "s/^$1=//p" .env | tail -n 1 | sed "s/^'\(.*\)'\$/\1/; s/^\"\(.*\)\"\$/\1/; s/^{}\$//"
}

generate_secrets() {
    if command -v php >/dev/null 2>&1; then
        php scripts/generate-env-secrets.php
    else
        docker run --rm -v "$PWD:/app:ro" php:8.5.12-cli-bookworm php /app/scripts/generate-env-secrets.php
    fi
}

if [ ! -f .env ]; then
    cp .env.example .env
    chmod 600 .env
    log ".env created from .env.example"
fi

MISSING=0
for name in "${SECRETS[@]}"; do
    [ -n "$(value "$name")" ] || MISSING=$((MISSING + 1))
done
if [ "$MISSING" -eq "${#SECRETS[@]}" ]; then
    generate_secrets >> .env
    log "secrets generated once and appended to .env (keep this file in your secret store)"
elif [ "$MISSING" -gt 0 ]; then
    log "ERROR: .env holds some of the secrets but not all of ${SECRETS[*]}: complete it by hand, nothing is overwritten"
    exit 2
fi

if [ -z "$(value ADMIN_EMAIL)" ] || [ -z "$(value ADMIN_PASSWORD)" ]; then
    log "ERROR: set ADMIN_EMAIL and ADMIN_PASSWORD in .env (first administrator), then run this command again"
    exit 2
fi

log "building the image and starting the stack"
BUILD_SHA="$(git rev-parse HEAD 2>/dev/null || printf 'unknown')" compose up -d --build

log "waiting for the application (at most $TIMEOUT s)"
DEADLINE=$(( $(date +%s) + TIMEOUT ))
while :; do
    CONTAINER="$(compose ps -q app 2>/dev/null || true)"
    STATE="$(docker inspect "$CONTAINER" --format '{{.State.Status}} {{.State.Health.Status}}' 2>/dev/null || printf 'unknown unknown')"
    case "$STATE" in
        "running healthy") break ;;
        exited*|dead*)
            log "ERROR: the application stopped (${STATE% *}); its log follows"
            compose logs --no-color app >&2
            exit 1 ;;
    esac
    if [ "$(date +%s)" -ge "$DEADLINE" ]; then
        log "ERROR: the application is not healthy after $TIMEOUT s ($STATE); its log follows"
        compose logs --no-color app >&2
        exit 1
    fi
    sleep 5
done

log "application healthy on http://$(value APP_BIND_ADDRESS | sed 's/^$/127.0.0.1/'):$(value APP_PORT | sed 's/^$/8000/')"
log "log of this start: docker compose logs app"
