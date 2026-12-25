#!/bin/bash
# Run only against the existing disposable TPE Compose project's warehouse_test.
set -euo pipefail
cd "$(dirname "$0")/.."
variant=${1:-all}
case "$variant" in all|charge|both|lock) ;; *) echo 'Usage: bash parity/run.sh [all|charge|both|lock]' >&2; exit 2;; esac
lab(){ bash stack "$@"; }
sql(){ lab exec -T db psql -X -v ON_ERROR_STOP=1 -qAt -U warehouse -d warehouse_test "$@"; }
compose=(run --rm --no-deps -T -e APP_ENV=testing -e DB_DATABASE=warehouse_test -e LOG_CHANNEL=null)
base=/srv/warehouse/app/Accounts
mounts=(-v "$PWD/parity:/opt/tpe-parity:ro" -v "$PWD/parity/Charge.php:$base/Charge.php:ro")
unit(){
    lab "${compose[@]}" "${mounts[@]}" app php vendor/bin/phpunit --colors=never --do-not-cache-result "$@"
}
calls(){
    sql -c "SELECT coalesce(sum(calls),0) FROM pg_stat_statements
             WHERE dbid=(SELECT oid FROM pg_database WHERE datname=current_database())
               AND toplevel AND lower(ltrim(query)) LIKE 'select * from tpe.post(%'"
}
suite(){
    local before after
    before=$(calls)
    unit "$@"
    after=$(calls)
    if ((after<=before)); then echo 'No tpe.post executions recorded in warehouse_test.' >&2;exit 1;fi
    echo "Successful tpe.post executions observed by PostgreSQL during this suite: $((after-before))"
}
test "$(sql -c 'SELECT current_database()')" = warehouse_test
test "$(sql -c 'SHOW pg_stat_statements.track')" = all
lab "${compose[@]}" app php artisan migrate --force --no-interaction
sql -c 'CREATE EXTENSION IF NOT EXISTS pg_stat_statements'
sql <sql/post.sql
if [[ "$variant" != both ]]; then
    echo "Charge uses tpe.post. Top-up uses v1.5."
    if [[ "$variant" != lock ]]; then
        echo "Original Unit and Feature suites, unfiltered."
        suite
    fi
    unit /opt/tpe-parity/OldestLockTest.php
fi
if [[ "$variant" != charge ]]; then
    mounts+=(-v "$PWD/parity/TopUp.php:$base/TopUp.php:ro")
    observer=test_top_up_skips_settlement_sql_once_this_clients_invoices_are_paid
    echo "Both writes use tpe.post."
    if [[ "$variant" != lock ]]; then
        echo "Replacing only the Laravel SQL listener $observer with the PostgreSQL statement counter."
        suite --exclude-filter "$observer"
        unit /opt/tpe-parity/PostingParityTest.php
    fi
    unit /opt/tpe-parity/OldestLockTest.php
fi
