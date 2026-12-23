-- One consistent snapshot. Return failures only. NUMERIC sums prevent cross-client overflow.
WITH running AS (
    SELECT client_id, id, balance_after_cents,
           sum(delta_cents) OVER (PARTITION BY client_id ORDER BY id) AS expected
    FROM wallet_entries
), balances AS (
    SELECT client_id, sum(delta_cents) AS total FROM wallet_entries GROUP BY client_id
), totals AS (
    SELECT invoice_id, sum(amount_cents) AS total FROM orders
    WHERE invoice_id IS NOT NULL GROUP BY invoice_id
)
SELECT 'entry' AS violation, client_id, id AS record_id
FROM running WHERE expected <> balance_after_cents OR expected < 0
UNION ALL
SELECT 'balance', c.id, c.id FROM clients c LEFT JOIN balances b ON b.client_id = c.id
WHERE c.balance_cents <> coalesce(b.total, 0)
UNION ALL
SELECT 'order total', i.client_id, i.id FROM invoices i LEFT JOIN totals t ON t.invoice_id = i.id
WHERE i.total_cents IS DISTINCT FROM t.total
UNION ALL
SELECT 'payment', i.client_id, i.id FROM invoices i LEFT JOIN wallet_entries w ON w.invoice_id = i.id
WHERE (i.paid_at IS NULL) <> (w.id IS NULL) OR w.delta_cents <> -i.total_cents
LIMIT 50;
