-- psql -v ON_ERROR_STOP=1 -v clients=150000 -v orders=40 -f scripts/weekly-verify.sql
-- Inspect one snapshot after the weekly command and all 10,000 payments finish.
\set ON_ERROR_STOP on
BEGIN ISOLATION LEVEL REPEATABLE READ, READ ONLY;

WITH expected AS (
    SELECT id, balance_cents, :'orders'::int * 10 AS due,
           CASE WHEN (id - 1) % (:clients / 10000) <> 0 THEN 0
                WHEN ((id - 1) / (:clients / 10000)) % 2 = 0 THEN 1 ELSE -1 END AS movement
    FROM clients
), lines AS (
    -- Scan the largest table once. Both endpoints must equal the client's one invoice.
    SELECT client_id, count(*) AS items, min(invoice_id) AS first_bill, max(invoice_id) AS last_bill,
           bool_and(status = 'arrived' AND amount_cents = 10 AND invoice_id IS NOT NULL) AS valid
    FROM orders GROUP BY client_id
), journal AS (
    -- The client row lock orders entries by ledger ID. A payment can precede
    -- or follow settlement, so its receipt need not show the final balance.
    SELECT *, sum(delta_cents) OVER (PARTITION BY client_id ORDER BY id) AS running_balance
    FROM wallet_entries
), wallets AS (
    SELECT client_id, count(*) AS entries, bool_and(balance_after_cents = running_balance) AS valid,
           min(id) AS first_entry,
           min(id) FILTER (WHERE kind = 'opening' AND delta_cents = 2000) AS opening_id,
           max(invoice_id) FILTER (WHERE kind = 'settlement' AND delta_cents = -10 * :'orders'::int) AS paid_bill,
           max(balance_after_cents) FILTER (WHERE
               (kind = 'top-up' AND delta_cents = 1) OR
               (kind = 'charge' AND delta_cents = -1)
           ) AS posted_balance
    FROM journal GROUP BY client_id
), checks AS (
    -- Joins are unique by client, invoice primary key and receipt primary key.
    -- Missing records must fail even when a comparison returns SQL NULL.
    SELECT c.id, c.movement, l.items, c.balance_cents, i.total_cents,
           (l.valid AND l.items = :'orders'::int AND l.last_bill = i.id
            AND i.paid_at IS NOT NULL AND i.total_cents = c.due) IS TRUE AS billed,
           (w.valid AND w.entries = 2 + abs(c.movement) AND w.first_entry = w.opening_id
            AND w.paid_bill = i.id AND (w.posted_balance IS NOT NULL) = (c.movement <> 0)
            AND c.balance_cents = 2000 - c.due + c.movement) IS TRUE AS balanced,
           (r.status = 200 AND r.amount_cents = 1
            AND r.operation = CASE WHEN c.movement = 1 THEN 'top-up' ELSE 'charge' END
            AND r.response_body::jsonb = (jsonb_build_object(
                'client_id', c.id, 'currency', 'EUR',
                'balance', to_char(w.posted_balance * 0.01, 'FM9990.00')
            ) || CASE WHEN c.movement = 1 THEN '{"settled_invoice_ids":[]}' ELSE '{}' END::jsonb)
           ) IS TRUE AS receipted
    FROM expected c
    LEFT JOIN lines l ON l.client_id = c.id
    LEFT JOIN invoices i ON i.id = l.first_bill AND i.client_id = c.id
    LEFT JOIN wallets w ON w.client_id = c.id
    LEFT JOIN request_receipts r ON r.client_id = c.id AND r.key = 'weekly-' || c.id
), totals AS (
    SELECT count(*) AS customers, min(id) AS first_id, max(id) AS last_id,
           sum(items) AS linked_orders, sum(total_cents) AS billed_cents, sum(balance_cents) AS wallet_cents,
           count(*) FILTER (WHERE NOT billed) AS bad_invoices,
           count(*) FILTER (WHERE NOT balanced) AS bad_wallets,
           count(*) FILTER (WHERE movement <> 0 AND NOT receipted) AS bad_receipts,
           (SELECT count(*) FROM invoices) AS invoices,
           (SELECT count(*) FROM request_receipts) AS receipts,
           (SELECT count(*) = 1 AND bool_and(pending = '[]'
               AND extract(isodow FROM due_at AT TIME ZONE 'Europe/Vilnius') = 1
               AND (due_at AT TIME ZONE 'Europe/Vilnius')::time = time '08:00')
            FROM billing_runs) AS week_complete
    FROM checks
)
SELECT *, (customers = :'clients'::int AND customers >= 10000 AND first_id = 1 AND last_id = customers
           AND :'orders'::int BETWEEN 1 AND 199 AND invoices = customers AND receipts = 10000
           AND bad_invoices = 0 AND bad_wallets = 0 AND bad_receipts = 0 AND week_complete) IS TRUE AS verified
FROM totals
\gset

\echo clients=:customers orders=:linked_orders invoices=:invoices receipts=:receipts billed_cents=:billed_cents wallet_cents=:wallet_cents
\if :verified
    \echo Weekly fixture verified.
\else
    \echo bad_invoices=:bad_invoices bad_wallets=:bad_wallets bad_receipts=:bad_receipts week_complete=:week_complete
    DO $$ BEGIN RAISE EXCEPTION 'Weekly fixture verification failed'; END $$;
\endif
COMMIT;
