#!/bin/sh
set -eu
cd "$(dirname "$0")/.."
project="warehouse-smoke-$(date +%s)-$$"
# Let Docker allocate a free loopback port for this temporary stack.
export BILLING_PORT=0
stack() { docker compose -p "$project" "$@"; }
cleanup() {
    if [ "$?" != 0 ]; then stack logs --tail 60 || true; fi
    stack down --volumes --remove-orphans --rmi local
}
trap cleanup EXIT
# Do not let the Monday scheduler consume the unbilled fixtures before the first assertion.
stack up -d --build --wait --wait-timeout 180 app
stack exec -T -e SMOKE_DEMO=1 app php scripts/smoke.php
stack exec -T app php artisan test --without-tty
stack exec -T app php vendor/bin/phpunit tests/Scale
# Reset only the test DB of this throwaway project, after its schema already exists.
stack exec -T -e APP_ENV=testing app php artisan migrate:fresh --seed --force
stack exec -T app php artisan billing:reconcile
# Leave the HTTP workers running with their original sockets. Replaying a
# committed key must still work when only PostgreSQL has restarted.
stack restart db
stack up -d --wait --wait-timeout 180 db
stack exec -T -e SMOKE_DEMO=1 app php scripts/smoke.php --after-restart
stack down
stack up -d --wait --wait-timeout 180 app scheduler
stack exec -T -e SMOKE_DEMO=1 app php scripts/smoke.php --after-restart
stack exec -T app php artisan billing:reconcile
