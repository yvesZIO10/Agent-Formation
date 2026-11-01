#!/bin/sh
set -e

# Run a command as the unprivileged web user (setpriv replaces the process,
# so the last call keeps supervisord as PID 1 with no extra root process).
as_www_data() {
    setpriv --reuid=www-data --regid=www-data --init-groups -- "$@"
}

# Ensure required directories exist
mkdir -p /var/www/html/var/cache \
         /var/www/html/var/log \
         /var/www/html/var/private/uploads \
         /var/www/html/var/private/embeddings \
         /var/www/html/public/uploads

# The application cache (route map, compiled templates, options) lives in a
# persistent volume: clear it at every start so a new release is never served
# with the previous release's cached route table.
find /var/www/html/var/cache -mindepth 1 -delete

# Ensure proper permissions for web server user
chown -R www-data:www-data /var/www/html/var /var/www/html/public/uploads

# Refuse to start with empty keyrings: the application would boot but fail
# at the first audited action (for example the login) with an HTTP 500.
keyring_missing() {
    # $1 = JSON keyring value, $2 = current version value
    case "$2" in
        ''|0) return 0 ;;
    esac
    case "$1" in
        ''|'{}') return 0 ;;
    esac
    return 1
}

if keyring_missing "$AUDIT_LOG_HMAC_KEYS" "$AUDIT_LOG_HMAC_CURRENT_VERSION" \
    || keyring_missing "$BYOK_KEK_KEYRING" "$BYOK_KEK_CURRENT_VERSION"; then
    echo "ERROR: AUDIT_LOG_HMAC_KEYS and BYOK_KEK_KEYRING must be configured (with their *_CURRENT_VERSION >= 1)." >&2
    echo "Generate them once with: php scripts/generate-env-secrets.php >> .env" >&2
    echo "(or: docker run --rm -v \"\${PWD}:/app\" php:8.2-cli php /app/scripts/generate-env-secrets.php >> .env)" >&2
    exit 1
fi

# Configuration preflight: boot the application once, so that every production
# guard (DEBUG, CACHE, JWT secret, keyrings, database driver) stops the
# container before it serves anything, whatever RUN_MIGRATIONS says.
if ! preflight="$(as_www_data php /var/www/html/bin/console list 2>&1)"; then
    echo "ERROR: the application refuses to start with this configuration:" >&2
    echo "$preflight" >&2
    exit 1
fi
# A tolerated exception (SQLite in production) is reported in the container log.
printf '%s\n' "$preflight" | grep 'security.WARNING' >&2 || true

# Execute migrations if RUN_MIGRATIONS=true
if [ "$RUN_MIGRATIONS" = "true" ]; then
    echo "Running database migrations..."
    as_www_data php /var/www/html/bin/console migrations:migrate --no-interaction
    echo "Ensuring default admin account exists..."
    as_www_data php /var/www/html/scripts/create_admin.php
fi

# The container's stdout/stderr pipes are created by the runtime for root.
# Hand them to the web user so that supervisord, nginx, php-fpm and the cron
# runner can reopen /dev/stdout, /dev/stderr and /proc/self/fd/* (runc does
# the same for images that declare a non-root USER). /proc/$$ is this shell:
# its streams are the container's, whatever the redirections of this line.
chown www-data:www-data /proc/$$/fd/1 /proc/$$/fd/2 \
    || echo "WARNING: standard streams could not be handed to www-data; process logs may fail." >&2

# Replace this shell by the main command running as the unprivileged web user:
# supervisord (PID 1), nginx (port 8080), php-fpm (port 9000) and the cron
# runner all run as www-data.
exec setpriv --reuid=www-data --regid=www-data --init-groups -- "$@"
