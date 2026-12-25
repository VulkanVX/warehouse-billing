#!/bin/sh
set -eu
cd "$(dirname "$0")/.."
project="warehouse-demo-check-$(date +%s)-$$"
export BILLING_PORT=0 DEMO_PORT=0
stack() { docker compose -p "$project" "$@"; }
cleanup() {
    if [ "$?" != 0 ]; then stack logs --tail 40 || true; fi
    stack down --volumes --rmi local
}
trap cleanup EXIT
stack up -d --build --wait --wait-timeout 180
# Settle the regular sample orders before taking the snapshot, even on a scheduler boundary.
stack exec -T app php artisan invoices:generate --json
account() { stack exec -T app php -r 'readfile("http://127.0.0.1:8000/clients/2") || exit(1);'; }
before=$(account)
probe() {
    stack exec -T gateway wget -qO- "http://127.0.0.1:8090/$1ready?stack=1" |
        grep -Fq "\"stack\":\"$2\""
}
probe '' traditional
probe 'tpe/' optimized
stack exec -T -e WEEKLY_FULL="${WEEKLY_FULL:-0}" demo php scripts/demo-smoke.php
stack exec -T -e WEEKLY_FULL="${WEEKLY_FULL:-0}" tpe-demo php scripts/demo-smoke.php
after=$(account)
if [ "$before" != "$after" ]; then
    echo "Demo actions changed the regular API account." >&2
    exit 1
fi
echo "Combined startup and API isolation checks passed."
