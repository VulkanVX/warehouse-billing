<?php

declare(strict_types=1);

namespace App\Billing;

use App\Orders\OrderStatus;
use Illuminate\Support\Facades\DB;

final class IssueInvoice
{
    /** @param list<int> $clientIds Clients locked by ClientTransaction. */
    public function execute(array $clientIds): int
    {
        $billable = OrderStatus::BILLABLE;

        // Sum and link the exact same locked rows. A row locked by another writer
        // fails the client (NOWAIT) instead of dropping a line from the bill. NUMERIC -> bigint rejects
        // overflow per invoice. The database also checks the linked totals.
        $ids = '{'.implode(',', $clientIds).'}';
        $result = DB::selectOne(<<<SQL
            WITH picked AS MATERIALIZED (
                SELECT id, client_id, amount_cents FROM orders
                WHERE client_id = ANY(?::bigint[]) AND {$billable}
                ORDER BY client_id, id FOR UPDATE NOWAIT
            ), issued AS (
                INSERT INTO invoices (client_id, total_cents)
                SELECT client_id, sum(amount_cents)::bigint FROM picked
                GROUP BY client_id ORDER BY client_id
                RETURNING id, client_id
            ), linked AS (
                UPDATE orders AS o SET invoice_id = i.id
                FROM picked AS p JOIN issued AS i USING (client_id)
                WHERE o.id = p.id AND o.client_id = ANY(?::bigint[]) AND {$billable}
                RETURNING o.id
            )
            SELECT (SELECT count(*) FROM picked) AS picked,
                   (SELECT count(*) FROM linked) AS linked,
                   (SELECT count(*) FROM issued) AS issued
            SQL, [$ids, $ids], false);

        if ($result->picked !== $result->linked) {
            throw new BillingInvariant('Invoice order count mismatch');
        }

        return (int) $result->issued;
    }
}
