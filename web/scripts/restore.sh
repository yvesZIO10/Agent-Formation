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
    s3 "${BACKUP_S3_ENDPOINT%/}/$BACKUP_S3_BUCKET/?list-type=2&delimiter=/" \
        | grep -o '<Prefix>[0-9-]*/</Prefix>' | sed 's/<[^>]*>//g; s#/$##'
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

docker compose stop app media-worker
# As the administrator of the database, inside its container: an empty base, then the backup.
docker compose exec -T db sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -uroot -e "DROP DATABASE IF EXISTS \`$MYSQL_DATABASE\`; CREATE DATABASE \`$MYSQL_DATABASE\`; GRANT ALL ON \`$MYSQL_DATABASE\`.* TO \`$MYSQL_USER\`@\`%\`;"'
decrypt < "$WORK/base.sql.gz.enc" | gunzip \
    | docker compose exec -T db sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec mysql -uroot "$MYSQL_DATABASE"'
decrypt < "$WORK/fichiers.tar.gz.enc" \
    | docker compose run --rm --no-deps -T --entrypoint sh app -c 'rm -rf /var/www/html/var/private /var/www/html/public/uploads/* && tar -C /var/www/html -xzf -'
docker compose up -d
log "Sauvegarde du $DAY restaurée. L'index de l'assistant se reconstruit : Statut, Reconstruire l'index."
