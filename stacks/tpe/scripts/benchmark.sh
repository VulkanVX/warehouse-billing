#!/bin/sh
set -eu
cd "$(dirname "$0")/.."
project="warehouse-tpe-bench-$(date +%s)-$$"
export BILLING_PORT=0
stack() { docker compose -p "$project" -f compose.yaml "$@"; }
cleanup() { stack down --volumes --rmi local >&2; }

measure() {
    # Reset only the new, disposable Compose project. No scheduler can claim its fixtures.
    stack exec -T db psql -X -v ON_ERROR_STOP=1 -U warehouse -d warehouse >&2 <<'SQL'
        TRUNCATE clients, invoices, invoice_lines, orders, wallet_entries, request_receipts RESTART IDENTITY;
        INSERT INTO clients (name, balance_cents)
        SELECT 'Bench ' || n, 2000 FROM generate_series(1, 10000) AS n;
        INSERT INTO wallet_entries (client_id, kind, delta_cents, balance_after_cents)
        SELECT id, 'opening', balance_cents, balance_cents FROM clients;
        INSERT INTO orders (client_id, amount_cents, status)
        SELECT id, 100, 'arrived' FROM clients CROSS JOIN generate_series(1, 10);
        ANALYZE;
SQL
    stack exec -T -e BENCHMARK_DEMO=1 app php scripts/benchmark.php "$1"
}

if [ "$#" != 0 ]; then echo "Usage: sh scripts/benchmark.sh" >&2; exit 2; fi
trap cleanup EXIT
stack up -d --build --wait --wait-timeout 180 app >&2
for round in 1 2 3 4 5; do measure "$round"; done
