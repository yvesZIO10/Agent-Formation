#!/usr/bin/env bash
# Starts everything in one command, from a fresh clone. Docker is the only need.
#
#   bash scripts/first-start.sh
#
# 1. Creates .env from .env.example when there is none.
# 2. Generates once what a machine needs and nobody has to choose: the secrets
#    and the password of the first administrator. What exists is never replaced,
#    so a second run changes nothing.
# 3. Builds the image (screens included), starts the stack and waits for it.
# 4. Prints the addresses and what to do next.
#
# Exit code 0 when the application answers, 1 when it does not start, 2 when
# .env must be completed by hand.

set -euo pipefail
cd "$(dirname "$(readlink -f "$0")")/.."

TIMEOUT="${FIRST_START_TIMEOUT:-900}"
SECRETS=(JWT_TOKEN APP_ENCRYPTION_KEY AUDIT_LOG_HMAC_KEYS OPTION_KEK_KEYRING DB_PASSWORD MYSQL_ROOT_PASSWORD)

log() {
    printf '\n==> %s\n' "$*" >&2
}

fail() {
    printf '\nERREUR : %s\n' "$*" >&2
}

compose() {
    docker compose "$@"
}

# Last value of a variable in .env, without surrounding quotes; empty when
# unset. An empty keyring, {} as in .env.example, counts as unset.
value() {
    sed -n "s/^$1=//p" .env | tail -n 1 | tr -d '\r' | sed "s/^'\(.*\)'\$/\1/; s/^\"\(.*\)\"\$/\1/; s/^{}\$//"
}

generate_secrets() {
    if command -v php >/dev/null 2>&1 && php -r 'exit(PHP_VERSION_ID >= 80000 ? 0 : 1);'; then
        php scripts/generate-env-secrets.php
    else
        docker run --rm -i php:8.5.12-cli-bookworm php < scripts/generate-env-secrets.php
    fi
}

if ! docker info >/dev/null 2>&1; then
    fail "Docker ne répond pas. Installez Docker Desktop, démarrez-le, puis relancez cette commande."
    exit 1
fi

if [ ! -f .env ]; then
    cp .env.example .env
    chmod 600 .env
    log "Fichier .env créé. Rien à remplir : les valeurs locales sont prêtes."
fi

MISSING=0
for name in "${SECRETS[@]}"; do
    [ -n "$(value "$name")" ] || MISSING=$((MISSING + 1))
done
if [ "$MISSING" -eq "${#SECRETS[@]}" ]; then
    generate_secrets >> .env
    log "Secrets générés une fois pour toutes dans .env."
elif [ "$MISSING" -gt 0 ]; then
    fail ".env contient certains secrets mais pas tous (${SECRETS[*]}). Complétez-le à la main : rien n'est écrasé."
    exit 2
fi

# The secrets of the side services came later: an older .env gets them added,
# never replaced. Until then they fell back to JWT_TOKEN, the session key.
for name in DEMO_BROWSER_SECRET WEBINAR_RELAY_SECRET; do
    if [ -z "$(value "$name")" ]; then
        printf '%s=%s\n' "$name" "$(od -An -tx1 -N32 /dev/urandom | tr -d ' \n')" >> .env
        log "$name ajouté à .env."
    fi
done

# The keys of the video storage and of the media worker, in a file of their own.
if [ ! -f .env.media ]; then
    umask 077
    {
        printf 'MEDIA_S3_ACCESS_KEY=%s\n' "$(od -An -tx1 -N12 /dev/urandom | tr -d ' \n')"
        printf 'MEDIA_S3_SECRET_KEY=%s\n' "$(od -An -tx1 -N24 /dev/urandom | tr -d ' \n')"
        printf 'MEDIA_WORKER_TOKEN=%s\n' "$(od -An -tx1 -N32 /dev/urandom | tr -d ' \n')"
    } > .env.media
    log "Clés du stockage des vidéos générées dans .env.media."
fi

# The token of the film studio, in a file of its own: the studio never reads the keys of the storage.
# Its key is the one of the administration (Settings → Claude); a key of its own can be added here instead.
if [ ! -f .env.film ]; then
    umask 077
    printf 'FILM_STUDIO_TOKEN=%s
' "$(od -An -tx1 -N32 /dev/urandom | tr -d ' 
')" > .env.film
    log "Jeton de l'atelier de films généré dans .env.film (il travaille avec la clé de l'administration, Paramètres → Claude ; il démarre avec COMPOSE_PROFILES=films dans .env)."
fi

# The key of the search index of the assistant (lot 7), shared by the index and the application only.
if [ ! -f .env.qdrant ]; then
    umask 077
    printf 'QDRANT__SERVICE__API_KEY=%s\n' "$(od -An -tx1 -N32 /dev/urandom | tr -d ' \n')" > .env.qdrant
    log "Clé de l'index de recherche générée dans .env.qdrant."
fi

if [ -z "$(value ADMIN_EMAIL)" ]; then
    fail "renseignez ADMIN_EMAIL dans .env (premier administrateur), puis relancez."
    exit 2
fi
if [ -z "$(value ADMIN_PASSWORD)" ]; then
    printf 'ADMIN_PASSWORD=%s\n' "$(od -An -tx1 -N12 /dev/urandom | tr -d ' \n')" >> .env
fi

log "Construction des images et démarrage. La première fois, comptez quelques minutes."
BUILD_SHA="$(git rev-parse HEAD 2>/dev/null || printf 'unknown')" compose up -d --build

log "Attente de l'application (au plus $TIMEOUT s)."
DEADLINE=$(( $(date +%s) + TIMEOUT ))
while :; do
    CONTAINER="$(compose ps -q app 2>/dev/null || true)"
    STATE="$(docker inspect "$CONTAINER" --format '{{.State.Status}} {{.State.Health.Status}}' 2>/dev/null || printf 'unknown unknown')"
    case "$STATE" in
        "running healthy") break ;;
        exited*|dead*|restarting*)
            fail "l'application s'est arrêtée (${STATE% *}). Son journal :"
            compose logs --no-color --tail 40 app >&2
            exit 1 ;;
    esac
    if [ "$(date +%s)" -ge "$DEADLINE" ]; then
        fail "l'application ne répond pas après $TIMEOUT s ($STATE). Son journal :"
        compose logs --no-color --tail 40 app >&2
        exit 1
    fi
    sleep 3
done

if [ "$(value ENVIRONMENT)" = "prod" ]; then
    # The server (docs/EXPLOITATION.md): Caddy serves the domain in HTTPS.
    URL="https://$(value SITE_DOMAIN)"
    MAIL="envoyés par $(value SMTP_HOST) : identifiant et clé dans $URL/admin/settings/smtp"
    KEY="votre clé Paystack (sk_live_...)"
    # Not on the screen of a server: it is read once, then changed.
    PASSWORD="ADMIN_PASSWORD de .env, à changer à la première connexion"
else
    HOST="$(value APP_BIND_ADDRESS)"
    PORT="$(value APP_PORT)"
    URL="http://${HOST:-127.0.0.1}:${PORT:-8000}"
    MAIL="reçus sur http://127.0.0.1:$(value MAILPIT_UI_PORT)"
    KEY="votre clé Paystack de test (sk_test_...)"
    PASSWORD="$(value ADMIN_PASSWORD)"
fi

cat <<MESSAGE

  Agent-Formation est démarré.

  Application      $URL
  E-mails          $MAIL

  Super-admin      $URL/admin
    e-mail         $(value ADMIN_EMAIL)
    mot de passe   $PASSWORD

  Une seule chose reste à faire avant de payer : saisir $KEY
  dans $URL/admin/settings/payments/paystack
  Ensuite, inscrivez une entreprise sur $URL/signup

  Journal : docker compose logs app        Arrêt : docker compose down

MESSAGE
