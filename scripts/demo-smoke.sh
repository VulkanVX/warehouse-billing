#!/bin/sh
set -eu
cd "$(dirname "$0")/.."
project="warehouse-demo-check-$(date +%s)-$$"
export DEMO_PORT=0
stack() { docker compose -p "$project" -f compose.demo.yaml "$@"; }
cleanup() {
    if [ "$?" != 0 ]; then stack logs --tail 40 || true; fi
    stack down --volumes --rmi local
}
trap cleanup EXIT
stack up -d --build --wait --wait-timeout 180
stack exec -T -e WEEKLY_FULL="${WEEKLY_FULL:-0}" demo php scripts/demo-smoke.php
