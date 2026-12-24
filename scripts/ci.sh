#!/bin/sh
set -eu
cd "$(dirname "$0")/.."
docker compose config --quiet
docker compose -f compose.demo.yaml config --quiet
sh scripts/smoke.sh
sh scripts/demo-smoke.sh
