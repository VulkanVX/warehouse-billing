<?php

declare(strict_types=1);

namespace App\Billing;

use App\Orders\OrderStatus;
use Illuminate\Support\Facades\DB;

final class IssueInvoice
{
    /** @param list<int> $clientIds Clients locked by ClientTransaction. */
    public function execute(array $clientIds, bool $directLink = false, ?WeeklyStatements $statements = null): int
    {
        $billable = OrderStatus::BILLABLE;

        // Sum and link the exact same locked rows. A row locked by another writer
        // fails the client (NOWAIT) instead of dropping a line from the bill. NUMERIC -> bigint rejects
        // overflow per invoice. The database also checks the linked totals.
        $ids = '{'.implode(',', $clientIds).'}';
        if ($directLink) {
            // A foreign-key check can cache a scan while invoices is still
            // empty. Prefer the existing unique index for this transaction.
            $settings = 'SET LOCAL enable_seqscan = off';
            // Restrict the keyed guard lookup to this scheduled transaction.
            if (getenv('TPE_GUARD_KEYS') === '1') {
                $settings .= "; SET LOCAL tpe.guard_keys = 'on'";
            }
            DB::unprepared($settings);
        }
        // A tuple address is valid only for this statement, after NOWAIT locked the row.
        // Keep the logical identity check and the original count/trigger checks.
        $address = $directLink ? 'ctid AS slot, tableoid AS source_table,' : '';
        $identity = $directLink
            ? 'o.ctid = p.slot AND o.tableoid = p.source_table AND o.id IS NOT DISTINCT FROM p.id AND o.client_id IS NOT DISTINCT FROM p.client_id'
            : 'o.id = p.id';
        // The direct join checks the very same locked client's identity. Avoid
        // evaluating the array twice per order. Keep the manual scope explicit.
        $scope = $directLink ? '' : ' AND o.client_id = ANY(?::bigint[])';
        $sql = <<<SQL
            WITH picked AS MATERIALIZED (
                SELECT {$address} id, client_id, amount_cents FROM orders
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
                WHERE {$identity}{$scope} AND {$billable}
                RETURNING o.id
            ), consumed AS (
                -- Same statement snapshot as picked. New arrivals in another
                -- transaction keep their own hints for the next scan.
                DELETE FROM arrival_hints WHERE client_id = ANY(ARRAY(SELECT client_id FROM issued))
            )
            SELECT (SELECT count(*) FROM picked) AS picked,
                   (SELECT count(*) FROM linked) AS linked,
                   (SELECT count(*) FROM issued) AS issued
            SQL;
        $bindings = $directLink ? [$ids] : [$ids, $ids];
        $result = $statements?->summary($sql, $bindings) ?? DB::selectOne($sql, $bindings, false);

        if ($result->picked !== $result->linked) {
            throw new BillingInvariant('Invoice order count mismatch');
        }

        return (int) $result->issued;
    }
}
