#!/bin/sh
set -eu
cd "$(dirname "$0")/.."
project="warehouse-bench-$(date +%s)-$$"
export BILLING_PORT=0
stack() {
    compose=compose.yaml
    if [ "$version" != current ]; then compose="$root/$version/compose.yaml"; fi
    docker compose -p "$project-$version" -f "$compose" "$@"
}
cleanup() {
    for version in $versions; do
        stack down --volumes --rmi local >&2
    done
}

measure() {
    # Reset only the new, disposable Compose project. No scheduler can claim its fixtures.
    stack exec -T db psql -X -v ON_ERROR_STOP=1 -U warehouse -d warehouse >&2 <<'SQL'
        TRUNCATE clients, invoices, orders, wallet_entries, request_receipts RESTART IDENTITY;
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

# With no arguments this works in a source ZIP, too.
versions=current
if [ "$#" = 0 ]; then
    version=current
    trap cleanup EXIT
    stack up -d --build --wait --wait-timeout 180 app >&2
    for round in 1 2 3 4 5; do measure "$round"; done
    exit
fi

if [ "$1" != --compare ]; then echo "Usage: sh scripts/benchmark.sh [--compare]" >&2; exit 2; fi
root=$(mktemp -d)
echo "Comparison directory: $root" >&2
versions="before after"
for version in $versions; do
    mkdir "$root/$version"
    revision=2b7ef26
    if [ "$version" = after ]; then revision=76fdc72; fi
    git archive -o "$root/$version.tar" "$revision"
    tar xf "$root/$version.tar" -C "$root/$version"
    cp scripts/benchmark.php "$root/$version/scripts/"
done
trap cleanup EXIT
for version in $versions; do
    stack up -d --build --wait --wait-timeout 180 app >&2
done
for n in 1 2 3 4 5 6 7 8 9 10; do
    for version in before after; do measure "$((2*n - 1))" >> "$root/$version.jsonl"; done
    for version in after before; do measure "$((2*n))" >> "$root/$version.jsonl"; done
done
