#!/usr/bin/env bash
# Puts the server on the last main (docs/EXPLOITATION.md), in one command:
#
#   bash web/scripts/update.sh
#
# Fetches the code, rebuilds, restarts (the migrations run at the start of the
# application) and waits for it, then removes the images left by the previous build.

set -euo pipefail
cd "$(dirname "$(readlink -f "$0")")/.."

git pull --ff-only
bash scripts/first-start.sh
docker image prune -f >/dev/null
