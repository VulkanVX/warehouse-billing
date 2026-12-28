<?php

declare(strict_types=1);

namespace App\Billing;

use App\Orders\OrderStatus;
use Generator;
use Illuminate\Support\Facades\DB;

final class CandidateClients
{
    public const int PAGE_SIZE = 500;

    /** @return Generator<int, array<int, int>> Pages of client ID => already counted open invoices, or 0 for work. */
    public function scan(): Generator
    {
        $after = 0;
        $limit = self::PAGE_SIZE;
        $billable = OrderStatus::BILLABLE;

        // Bound each input before merging. Offset pagination would skip clients
        // as payments and order links remove them from the candidate set.
        do {
            $page = DB::select(<<<SQL
                WITH arrivals AS (
                    SELECT h.client_id
                    FROM (
                        SELECT DISTINCT ON (client_id) client_id,
                               min(first_id) OVER w AS lo, max(last_id) OVER w AS hi
                        FROM arrival_hints WHERE client_id > ?
                        WINDOW w AS (PARTITION BY client_id)
                        ORDER BY client_id
                    ) h
                    JOIN LATERAL (
                        SELECT FROM orders o
                        WHERE o.client_id = h.client_id AND o.id BETWEEN h.lo AND h.hi AND {$billable}
                        ORDER BY o.id DESC LIMIT 1
                    ) ready ON true
                    ORDER BY h.client_id LIMIT {$limit}
                ), oldest AS (
                    SELECT DISTINCT ON (client_id) client_id, total_cents,
                           count(*) OVER (PARTITION BY client_id) AS open_count
                    FROM invoices
                    WHERE paid_at IS NULL AND client_id > ?
                    ORDER BY client_id, issued_at, id LIMIT {$limit}
                )
                SELECT coalesce(a.client_id, i.client_id) AS client_id,
                       CASE WHEN a.client_id IS NULL AND c.balance_cents < i.total_cents
                            THEN i.open_count ELSE 0 END AS skipped_open
                FROM arrivals a FULL JOIN oldest i USING (client_id)
                LEFT JOIN clients c ON c.id = i.client_id
                ORDER BY 1 LIMIT {$limit}
                SQL, [$after, $after], false);

            $counts = [];
            foreach ($page as $row) {
                $after = (int) $row->client_id;
                $counts[$after] = (int) $row->skipped_open;
            }
            if ($counts) {
                yield $counts;
            }
        } while (count($page) === $limit);
    }
}
