#!/bin/sh
# Starts every test run on the migrated schema, then runs the given command.
set -e
php bin/console migrations:migrate --no-interaction --allow-no-migration
exec "$@"
