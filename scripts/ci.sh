#!/bin/sh
set -eu
cd "$(dirname "$0")/.."
docker compose config --quiet
docker compose -f compose.demo.yaml config --quiet
docker compose -f compose.dual.yaml config --quiet
if command -v python3 >/dev/null 2>&1; then python3 scripts/demo-metrics.py; fi
sh scripts/smoke.sh
sh scripts/demo-smoke.sh
