#!/usr/bin/env bash
# The customer journey in a real browser, against the fake Paystack server and
# Mailpit, on a computer and on a phone. The stack is started with the fake
# server, then put back as it was.
#
#   bash scripts/first-start.sh    (once)
#   bash scripts/e2e.sh
#
# Screenshots of every screen land in tests/e2e/shots.

set -euo pipefail
cd "$(dirname "$(readlink -f "$0")")/.."

export ENVIRONMENT=test
export SITE_DOMAIN=127.0.0.1:8080
export PAYSTACK_BASE_URL=http://fake-paystack:8080

restore() {
    unset ENVIRONMENT SITE_DOMAIN PAYSTACK_BASE_URL
    docker compose --profile test rm -sf fake-paystack >/dev/null 2>&1 || true
    docker compose up -d --wait app >/dev/null 2>&1 || true
}
trap restore EXIT

rm -rf tests/e2e/shots
docker compose --profile test up -d --build --wait app mailpit fake-paystack
docker compose --profile test run --rm e2e
