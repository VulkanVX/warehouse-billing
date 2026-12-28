#!/bin/sh
set -eu
cd "$(dirname "$0")/.."
unset COMPOSE_FILE
docker compose -f compose.yaml config --quiet
docker compose -f compose.demo.yaml config --quiet
docker compose -f compose.dual.yaml config --quiet
docker compose -f stacks/traditional/compose.yaml config --quiet
docker compose -f stacks/tpe/compose.yaml config --quiet
echo "Testing Traditional"
sh stacks/traditional/scripts/smoke.sh
echo "Testing TPE"
sh stacks/tpe/scripts/smoke.sh
echo "Testing the dual demo"
sh scripts/demo-smoke.sh
