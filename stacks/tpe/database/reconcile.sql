-- One consistent snapshot. Return failures only. NUMERIC sums prevent cross-client overflow.
WITH running AS (
    SELECT client_id, id, balance_after_cents,
           sum(delta_cents) OVER (PARTITION BY client_id ORDER BY id) AS expected
    FROM wallet_entries
), balances AS (
    SELECT client_id, sum(delta_cents) AS total FROM wallet_entries GROUP BY client_id
), totals AS (
    SELECT invoice_id, client_id, sum(amount_cents) AS total, array_agg(id ORDER BY id) AS ids
    FROM orders WHERE invoice_id IS NOT NULL GROUP BY invoice_id, client_id
), pending AS (
    SELECT client_id, min(first_id) AS lo, max(last_id) AS hi
    FROM arrival_hints GROUP BY client_id
), violations AS (
SELECT 'entry' AS violation, client_id, id AS record_id
FROM running WHERE expected <> balance_after_cents OR expected < 0
UNION ALL
SELECT 'balance', c.id, c.id FROM clients c LEFT JOIN balances b ON b.client_id = c.id
WHERE c.balance_cents <> coalesce(b.total, 0)
UNION ALL
SELECT 'order total', i.client_id, i.id FROM invoices i LEFT JOIN totals t ON t.invoice_id = i.id
WHERE i.total_cents IS DISTINCT FROM t.total
UNION ALL
-- Include orphan orders even when both the header and its line list are missing.
SELECT 'invoice lines', coalesce(i.client_id, l.client_id, t.client_id), coalesce(i.id, l.invoice_id, t.invoice_id)
FROM invoices i FULL JOIN invoice_lines l ON l.invoice_id = i.id
FULL JOIN totals t ON t.invoice_id = coalesce(i.id, l.invoice_id)
WHERE i.id IS NULL OR l.client_id IS DISTINCT FROM i.client_id
   OR t.client_id IS DISTINCT FROM i.client_id OR l.order_ids IS DISTINCT FROM t.ids
UNION ALL
-- A cancelled order may leave a stale hint. Only missing coverage is unsafe.
SELECT 'arrival hint', o.client_id, o.id
FROM orders o LEFT JOIN pending h ON h.client_id = o.client_id
WHERE o.status = 'arrived' AND o.invoice_id IS NULL
  AND (h.client_id IS NULL OR o.id NOT BETWEEN h.lo AND h.hi)
UNION ALL
SELECT 'payment', i.client_id, i.id FROM invoices i LEFT JOIN wallet_entries w ON w.invoice_id = i.id
WHERE (i.paid_at IS NULL) <> (w.id IS NULL) OR w.delta_cents <> -i.total_cents
)
-- Startup must see a broken read index even if many unrelated wallets disagree.
SELECT * FROM violations
ORDER BY (violation IN ('arrival hint', 'invoice lines')) DESC
LIMIT 50;
