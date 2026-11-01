#!/usr/bin/env bash
# First start of the stack in one command (C2-21, US-005).
#
#   scripts/first-start.sh                  recette: docker-compose.yml and its override
#   scripts/first-start.sh --production     docker-compose.yml only
#
# 1. Creates .env from .env.example when there is none, with ENVIRONMENT=prod;
#    refuses to start while ENVIRONMENT is empty or "install" (open installer).
# 2. Generates the secrets once (JWT, audit and BYOK keyrings, MySQL
#    passwords) when .env holds none of them; an existing secret is never
#    replaced, so a second run changes nothing.
# 3. Stops while ADMIN_EMAIL or ADMIN_PASSWORD is empty: the first
#    administrator is created at the first start and nowhere else.
# 4. Builds the image, starts the stack and waits until the application is
#    healthy. On failure the log of the application is printed.
#
# Exit code 0 when the application answers, 1 when it does not start, 2 when
# .env must be completed by hand.

set -euo pipefail
cd "$(dirname "$(readlink -f "$0")")/.."

COMPOSE_ARGS=()
for argument in "$@"; do
    case "$argument" in
        --production) COMPOSE_ARGS=(-f docker-compose.yml) ;;
        *) echo "usage: $0 [--production]" >&2; exit 2 ;;
    esac
done
TIMEOUT="${FIRST_START_TIMEOUT:-600}"
SECRETS=(JWT_TOKEN AUDIT_LOG_HMAC_KEYS BYOK_KEK_KEYRING DB_PASSWORD MYSQL_ROOT_PASSWORD)

log() {
    printf '%s first-start: %s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$*" >&2
}

compose() {
    docker compose "${COMPOSE_ARGS[@]}" "$@"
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
        docker run --rm -v "$PWD:/app:ro" php:8.2.34-cli-bookworm@sha256:0d6ec82fde85307fd9c672527017fccf9bac55f254756f035e542f8c566b63c9 php /app/scripts/generate-env-secrets.php
    fi
}

if [ ! -f .env ]; then
    # .env.example says ENVIRONMENT=install for the web installer: left as is,
    # /install would be open to the first visitor of the new stack.
    sed 's/^ENVIRONMENT=.*/ENVIRONMENT=prod/; s/^CACHE=.*/CACHE=true/' .env.example > .env
    chmod 600 .env
    log ".env created from .env.example (ENVIRONMENT=prod)"
fi

case "$(value ENVIRONMENT)" in
    ''|install)
        log "ERROR: ENVIRONMENT is '$(value ENVIRONMENT)' in .env: the installer would be open to anyone; set ENVIRONMENT=prod"
        exit 2 ;;
esac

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

log "building the image and starting the stack (${COMPOSE_ARGS[*]:-docker-compose.yml + override})"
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
log "log of this start: docker compose ${COMPOSE_ARGS[*]} logs app"
