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
docker compose exec -T app tar -C /var/www/html -czf - var/private public/uploads \
    | encrypt > "$WORK/fichiers.tar.gz.enc"

for file in base.sql.gz.enc fichiers.tar.gz.enc; do
    s3 -T "$WORK/$file" "$(object "$DAY/$file")"
done
# What /health and Statut read: the time of the last backup in its bucket.
docker compose exec -T app touch /var/www/html/var/private/backup.ok
log "Sauvegarde du $DAY envoyée : $(du -ch "$WORK"/*.enc | tail -n 1 | cut -f1)."
