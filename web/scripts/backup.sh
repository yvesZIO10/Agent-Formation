#!/usr/bin/env bash
# The backup of the night (docs/EXPLOITATION.md), run by cron on the server:
#
#   bash scripts/backup.sh
#
# The database and the files sent to the platform, compressed then encrypted
# (AES-256, the passphrase of .env.backup), go to a bucket of their own: a
# folder per day, kept 30 days by the rule of the bucket. The videos stay in
# their own bucket, and the search index is rebuilt from the database.
#
# Exit code 0 when both files are in the bucket.

set -euo pipefail
cd "$(dirname "$(readlink -f "$0")")/.."
. scripts/backup-common.sh

DAY="$(date -u +%F)"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

log "Sauvegarde du $DAY."
# The password of the database stays in its container.
docker compose exec -T db sh -c 'MYSQL_PWD="$MYSQL_PASSWORD" exec mysqldump -u"$MYSQL_USER" --single-transaction --routines --triggers --no-tablespaces "$MYSQL_DATABASE"' \
    | gzip | encrypt > "$WORK/base.sql.gz.enc"
# Heartbeat files are rewritten every few seconds; exclude them and tolerate GNU tar exit 1 (file changed while reading).
TAR_RC=0
docker compose exec -T app sh -c '
    tar -C /var/www/html --warning=no-file-changed \
        --exclude=var/private/media-worker.seen \
        --exclude=var/private/film-studio.seen \
        -czf - var/private public/uploads
    rc=$?
    if [ "$rc" -eq 1 ]; then
        echo "tar: avertissement (fichier modifié pendant la lecture)" >&2
        exit 0
    fi
    exit "$rc"
' < /dev/null | encrypt > "$WORK/fichiers.tar.gz.enc" || TAR_RC=$?
if [ "$TAR_RC" -ne 0 ]; then
    log "ERREUR : archivage des fichiers échoué (code $TAR_RC)."
    exit "$TAR_RC"
fi

for file in base.sql.gz.enc fichiers.tar.gz.enc; do
    s3 -T "$WORK/$file" "$(object "$DAY/$file")"
done
# What /health and Statut read: the time of the last backup in its bucket.
docker compose exec -T app sh -c 'touch /var/www/html/var/private/backup.ok && chown www-data:www-data /var/www/html/var/private/backup.ok' < /dev/null
log "Sauvegarde du $DAY envoyée : $(du -ch "$WORK"/*.enc | tail -n 1 | cut -f1)."
