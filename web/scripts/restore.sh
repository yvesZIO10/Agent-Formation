#!/usr/bin/env bash
# Puts a backup of scripts/backup.sh back (docs/EXPLOITATION.md):
#
#   bash scripts/restore.sh              the days kept in the bucket
#   bash scripts/restore.sh 2026-11-19   restores that day
#
# The database and the files sent are replaced by those of the backup: what
# happened since is lost. Asks to type RESTAURER before touching anything.

set -euo pipefail
cd "$(dirname "$(readlink -f "$0")")/.."
. scripts/backup-common.sh

if [ $# -eq 0 ]; then
    LISTING="$(s3 "${BACKUP_S3_ENDPOINT%/}/$BACKUP_S3_BUCKET/?list-type=2&delimiter=/")"
    printf '%s\n' "$LISTING" \
        | grep -o '<Prefix>[0-9-]*/</Prefix>' | sed 's/<[^>]*>//g; s#/$##' || true
    exit 0
fi
DAY="$1"
if ! [[ "$DAY" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}$ ]]; then
    log "ERREUR : une date comme 2026-11-19."
    exit 2
fi

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
for file in base.sql.gz.enc fichiers.tar.gz.enc; do
    s3 -o "$WORK/$file" "$(object "$DAY/$file")"
done
# Read whole before anything changes: a wrong passphrase or a damaged file stops here.
decrypt < "$WORK/base.sql.gz.enc" | gzip -t
decrypt < "$WORK/fichiers.tar.gz.enc" | gzip -t
log "La sauvegarde du $DAY se lit."

if [ "${RESTORE_CONFIRM:-}" != "RESTAURER" ]; then
    printf 'La base et les fichiers envoyés vont être remplacés par ceux du %s. Tapez RESTAURER : ' "$DAY" >&2
    read -r answer
    [ "$answer" = "RESTAURER" ] || { log "Rien n'a changé."; exit 1; }
fi

# Stop only active writer services present in the current topology (1-node, 2-node Control Plane, or films profile).
RUNNING_WRITERS="$(docker compose ps --services --status running 2>/dev/null | grep -E '^(app|media-worker|film-studio|webinar-relay)$' || true)"
if [ -n "$RUNNING_WRITERS" ]; then
    # shellcheck disable=SC2086
    docker compose stop $RUNNING_WRITERS
fi
# The studios the launcher lit write too. Their films are taken up again after the restore.
docker ps -q --filter label=demobox.film | xargs -r docker stop > /dev/null
# As the administrator of the database, inside its container: an empty base, then the backup.
docker compose exec -T db sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -uroot -e "DROP DATABASE IF EXISTS \`$MYSQL_DATABASE\`; CREATE DATABASE \`$MYSQL_DATABASE\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; GRANT ALL ON \`$MYSQL_DATABASE\`.* TO \`$MYSQL_USER\`@\`%\`;"' < /dev/null
decrypt < "$WORK/base.sql.gz.enc" | gunzip \
    | docker compose exec -T db sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec mysql -uroot "$MYSQL_DATABASE"'
decrypt < "$WORK/fichiers.tar.gz.enc" \
    | docker compose run --rm --no-deps -T --entrypoint sh app -c '
        rm -rf /var/www/html/var/private
        mkdir -p /var/www/html/public/uploads
        find /var/www/html/public/uploads -mindepth 1 -delete
        tar -C /var/www/html -xzf -
        mkdir -p /var/www/html/var/private
        touch /var/www/html/var/private/backup.ok
        chown -R www-data:www-data /var/www/html/var/private /var/www/html/public/uploads
    '
docker compose up -d
log "Sauvegarde du $DAY restaurée. L'index de l'assistant et de la base de connaissances se reconstruit : Statut, Reconstruire l'index."
