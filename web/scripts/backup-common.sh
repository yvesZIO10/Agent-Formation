# Shared by scripts/backup.sh and scripts/restore.sh: the settings of .env.backup,
# the encryption, and the bucket through curl (AWS signature, any S3: R2 here).

BACKUP_ENV_FILE="${BACKUP_ENV_FILE:-.env.backup}"

log() {
    printf '%s %s\n' "$(date -u +%FT%TZ)" "$*" >&2
}

# The passphrase is made once, then never replaced: without it, no backup reads.
if [ ! -f "$BACKUP_ENV_FILE" ]; then
    umask 077
    cat > "$BACKUP_ENV_FILE" <<CONF
# The bucket of the backups and its own key, limited to it (docs/EXPLOITATION.md).
BACKUP_S3_ENDPOINT=
BACKUP_S3_BUCKET=agent-formation-sauvegardes
BACKUP_S3_ACCESS_KEY=
BACKUP_S3_SECRET_KEY=
# Encrypts every backup. Keep a copy in the password manager: lost, the backups are lost.
BACKUP_PASSPHRASE=$(od -An -tx1 -N32 /dev/urandom | tr -d ' \n')
CONF
    log "$BACKUP_ENV_FILE créé : remplissez l'adresse du compartiment et sa clé."
fi
set -a
case "$BACKUP_ENV_FILE" in
    /*) . "$BACKUP_ENV_FILE" ;;
    *) . "./$BACKUP_ENV_FILE" ;;
esac
set +a
for name in BACKUP_S3_ENDPOINT BACKUP_S3_BUCKET BACKUP_S3_ACCESS_KEY BACKUP_S3_SECRET_KEY BACKUP_PASSPHRASE; do
    if [ -z "${!name:-}" ]; then
        log "ERREUR : $name est vide dans $BACKUP_ENV_FILE."
        exit 2
    fi
done

encrypt() {
    openssl enc -aes-256-cbc -pbkdf2 -iter 200000 -salt -pass env:BACKUP_PASSPHRASE
}

decrypt() {
    openssl enc -d -aes-256-cbc -pbkdf2 -iter 200000 -pass env:BACKUP_PASSPHRASE
}

object() {
    printf '%s/%s/%s' "${BACKUP_S3_ENDPOINT%/}" "$BACKUP_S3_BUCKET" "$1"
}

# A signed request: R2 reads the region « us-east-1 » as its own. The key goes
# through stdin, never on the command line that ps shows.
s3() {
    local ak sk
    ak="${BACKUP_S3_ACCESS_KEY//\\/\\\\}"
    ak="${ak//\"/\\\"}"
    sk="${BACKUP_S3_SECRET_KEY//\\/\\\\}"
    sk="${sk//\"/\\\"}"
    printf 'user = "%s:%s"\n' "$ak" "$sk" \
        | curl -fsS --retry 3 --aws-sigv4 "aws:amz:us-east-1:s3" --config - "$@"
}
