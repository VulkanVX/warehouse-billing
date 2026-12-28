<?php

declare(strict_types=1);

namespace App\Accounts;

use App\Shared\EurAmount;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class GetClient
{
    public function execute(int $clientId, InvoicePage $page): array
    {
        $after = '';
        $bindings = [$clientId];
        if ($page->issuedAt !== null) {
            $after = 'AND (issued_at, id) < (?::timestamptz, ?::bigint)';
            array_push($bindings, $page->issuedAt, $page->invoiceId);
        }

        // A successful link statement freezes exactly one ordered ID list.
        // Summary pages avoid this join, including the extra pagination row.
        $orders = $page->includeOrders ? "to_json(l.order_ids) AS order_ids," : '';
        $join = $page->includeOrders ? 'LEFT JOIN invoice_lines l ON l.invoice_id = i.id' : '';
        array_push($bindings, $page->limit + 1, $page->limit, $clientId);

        // One snapshot for balance, invoices and orders. Fetch one extra header
        // to detect a next page, but never expand that extra invoice's orders.
        $rows = DB::select(<<<SQL
            WITH page AS MATERIALIZED (
                SELECT id, client_id, number, issued_at, paid_at, total_cents
                FROM invoices
                WHERE client_id = ? $after
                ORDER BY issued_at DESC, id DESC
                LIMIT ?
            ), visible AS (
                SELECT * FROM page ORDER BY issued_at DESC, id DESC LIMIT ?
            )
            SELECT c.balance_cents, i.id, i.number, i.total_cents, i.paid_at,
                   to_char(i.issued_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"') AS issued_at,
                   $orders
                   (SELECT count(*) FROM page) AS page_count
            FROM clients c
            LEFT JOIN visible i ON i.client_id = c.id
            $join
            WHERE c.id = ?
            ORDER BY i.issued_at DESC, i.id DESC
            SQL, $bindings);

        if (! $rows) {
            throw new NotFoundHttpException;
        }
        $invoices = [];
        foreach ($rows as $row) {
            if ($row->id !== null) {
                $invoices[] = [
                    'id' => (int) $row->id,
                    'number' => (string) $row->number,
                    'issued_at' => $row->issued_at,
                    ...($page->includeOrders ? [
                        'order_ids' => json_decode($row->order_ids, flags: JSON_THROW_ON_ERROR),
                    ] : []),
                    'total' => EurAmount::format((int) $row->total_cents),
                    'status' => $row->paid_at === null ? 'open' : 'paid',
                ];
            }
        }
        $last = $rows[array_key_last($rows)];

        return [
            'client_id' => $clientId,
            'currency' => 'EUR',
            'balance' => EurAmount::format((int) $rows[0]->balance_cents),
            'invoices' => $invoices,
            'next_cursor' => $last->page_count > $page->limit
                ? InvoicePage::cursor($clientId, $last->issued_at, (int) $last->id)
                : null,
        ];
    }
}
