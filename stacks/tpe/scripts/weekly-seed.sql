-- Used only inside the disposable project created by weekly-benchmark.py.
\set ON_ERROR_STOP on
INSERT INTO clients (name, balance_cents)
SELECT 'Weekly ' || i, 2000 FROM generate_series(1, :clients) i;
INSERT INTO wallet_entries (client_id, kind, delta_cents, balance_after_cents)
SELECT id, 'opening', 2000, 2000 FROM clients;

-- Limit the pending foreign key checks in any one transaction.
SELECT format($$
    INSERT INTO orders (client_id, amount_cents, status)
    SELECT 1 + (i - 1) / %s, 10, 'arrived' FROM generate_series(%s, %s) i
$$, :orders, start_id * :orders + 1, (start_id + 10000) * :orders)
FROM generate_series(0, :clients - 1, 10000) start_id
\gexec
VACUUM (ANALYZE) clients;
VACUUM (ANALYZE) wallet_entries;
VACUUM (ANALYZE) orders;
CHECKPOINT;
