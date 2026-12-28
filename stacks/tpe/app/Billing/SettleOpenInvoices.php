<?php

declare(strict_types=1);

namespace App\Billing;

use Illuminate\Support\Facades\DB;

final class SettleOpenInvoices
{
    /** @return array{ids: list<int>, balance: ?int} No debit leaves the posted credit unchanged. */
    public function afterCredit(int $clientId): array
    {
        // WalletWriter has posted the credit under the client lock. Use a fresh
        // snapshot here, after any wait for billing, and probe invoices_open
        // before asking PostgreSQL to plan the full settlement statement.
        if (! DB::scalar('SELECT EXISTS (SELECT FROM invoices WHERE client_id = ? AND paid_at IS NULL)', [$clientId], false)) {
            return ['ids' => [], 'balance' => null];
        }

        $result = $this->settle([$clientId], $clientId);

        return [
            'ids' => $result->paid ? array_map('intval', explode(',', $result->ids)) : [],
            'balance' => $result->balance === null ? null : (int) $result->balance,
        ];
    }

    /**
     * @param  list<int>  $clientIds
     * @return array{paid: int, cents: string, open: int}
     */
    public function execute(array $clientIds, bool $directLinks = false, ?WeeklyStatements $statements = null): array
    {
        $result = $this->settle($clientIds, directLinks: $directLinks, statements: $statements);

        return [
            'paid' => (int) $result->paid,
            'cents' => $result->cents,
            'open' => (int) $result->outstanding - (int) $result->paid,
        ];
    }

    /**
     * Caller holds the client locks, for either a top-up or a billing group.
     * Since totals are positive, affordable running totals are exactly the
     * oldest fully payable invoices. No later invoice can jump a shortfall.
     *
     * @param  list<int>  $clientIds
     */
    private function settle(array $clientIds, ?int $creditClient = null, bool $directLinks = false, ?WeeklyStatements $statements = null): object
    {
        $walletIds = '{'.implode(',', $clientIds).'}';
        // Only a credit may stop early. The weekly and manual paths need the
        // exact outstanding count. Omit the oldest-bill subplan on those paths.
        $limit = '';
        $bindings = [$walletIds];
        if ($creditClient !== null) {
            // After paying the oldest bill, each cent can pay at most one more.
            $limit = <<<'SQL'
                LIMIT (
                    SELECT CASE WHEN b.total_cents > w.balance_cents THEN 0
                                ELSE 1 + (w.balance_cents - b.total_cents) END
                    FROM invoices b JOIN clients w ON w.id = b.client_id
                    WHERE b.client_id = ? AND b.paid_at IS NULL
                    ORDER BY b.issued_at, b.id LIMIT 1
                )
                SQL;
            $bindings[] = $creditClient;
        }
        $bindings[] = $creditClient;
        $sql = <<<SQL
            WITH locked AS MATERIALIZED (
                SELECT i.id, i.client_id, i.issued_at, i.total_cents, c.balance_cents
                FROM invoices i JOIN clients c ON c.id = i.client_id
                WHERE i.client_id = ANY(?::bigint[]) AND i.paid_at IS NULL
                ORDER BY i.client_id, i.issued_at, i.id
                {$limit}
                FOR UPDATE OF i
            ), running AS (
                SELECT *, balance_cents - sum(total_cents) OVER (
                    PARTITION BY client_id ORDER BY issued_at, id ROWS UNBOUNDED PRECEDING
                ) AS remaining
                FROM locked
            ), payable AS (
                SELECT * FROM running WHERE remaining >= 0
            ), balances AS (
                SELECT client_id, min(remaining)::bigint AS final_balance
                FROM payable GROUP BY client_id
            ), debited AS (
                UPDATE clients c SET balance_cents = p.final_balance
                FROM balances p
                WHERE c.id = p.client_id
                RETURNING c.id, c.balance_cents, c.balance_cents = p.final_balance AS valid
            ), posted AS (
                INSERT INTO wallet_entries (client_id, kind, delta_cents, balance_after_cents, invoice_id)
                SELECT p.client_id, 'settlement', -p.total_cents, p.remaining::bigint, p.id
                FROM payable p
                ORDER BY p.client_id, p.issued_at, p.id
                RETURNING id, invoice_id, delta_cents
            )
            SELECT (SELECT count(*) FROM locked) AS outstanding,
                   (SELECT count(*) FROM balances) = (SELECT count(*) FROM debited WHERE valid) AS balances_updated,
                   (SELECT balance_cents FROM debited WHERE id = ?::bigint) AS balance,
                   (SELECT count(*) FROM payable) AS expected,
                   count(*) AS paid, string_agg(invoice_id::text, ',' ORDER BY id) AS ids,
                   coalesce(-sum(delta_cents), 0)::text AS cents
            FROM posted
            SQL;
        $result = $statements?->summary($sql, $bindings) ?? DB::selectOne($sql, $bindings, false);

        if (! $result->balances_updated || $result->paid !== $result->expected) {
            throw new BillingInvariant('Missing settlement entries');
        }

        // Separate statement so the payment trigger sees the posted debits.
        // Only a top-up receipt needs the individual IDs decoded in PHP.
        if ($result->paid) {
            $sql = 'UPDATE invoices SET paid_at = clock_timestamp()
                WHERE id = ANY(?::bigint[]) AND paid_at IS NULL';
            $bindings = ['{'.$result->ids.'}'];
            if ($directLinks) {
                // Bound an invoices_open index scan to these already locked wallets.
                // The exact posted IDs and the affected-row check remain authoritative.
                $sql .= ' AND client_id = ANY(?::bigint[])';
                $bindings[] = $walletIds;
            }
            $changed = DB::update($sql, $bindings);
            if ($changed !== (int) $result->paid) {
                throw new BillingInvariant('Payment count mismatch');
            }
        }

        return $result;
    }
}
