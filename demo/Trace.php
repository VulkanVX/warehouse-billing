<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/** Local demo instrumentation only. Query text has placeholders, never interpolated bindings. */
final class Trace
{
    private array $events = [];
    private int $start;

    public function __construct()
    {
        $this->start = hrtime(true);
        foreach ([
            TransactionBeginning::class => 'BEGIN',
            TransactionCommitted::class => 'COMMIT',
            TransactionRolledBack::class => 'ROLLBACK',
        ] as $type => $label) {
            Event::listen($type, fn () => $this->record($label));
        }
        DB::listen(function (QueryExecuted $query) {
            $sql = trim($query->sql);
            $label = match (true) {
                str_contains($sql, 'WITH locked AS MATERIALIZED') => 'Settle the oldest affordable invoices',
                str_contains($sql, 'SELECT EXISTS (SELECT FROM invoices') => 'Check for open invoices after credit',
                str_contains($sql, 'UPDATE invoices SET paid_at') => 'Mark settled invoices paid',
                str_contains($sql, 'SET LOCAL lock_timeout') => 'Limit lock and statement waits',
                str_contains($sql, 'WHERE id = ? FOR NO KEY UPDATE') => 'Lock the client wallet',
                str_contains($sql, 'FOR NO KEY UPDATE') => 'Lock wallets in client order',
                str_contains($sql, 'INSERT INTO invoices') => 'Issue invoices and link orders',
                str_contains($sql, 'INSERT INTO wallet_entries') => 'Post wallet entries',
                str_contains($sql, 'request_receipts') => str_starts_with(strtolower($sql), 'select') ? 'Check saved reply' : 'Save reply',
                str_contains($sql, 'WITH page AS') => 'Read balance and invoice page',
                str_contains($sql, 'WITH arrivals AS') => 'Find billable clients',
                default => substr(preg_replace('/\s+/', ' ', $sql), 0, 68),
            };
            $this->events[] = ['label' => $label, 'ms' => $query->time, 'sql' => $sql];
        });
    }

    public function beginRequest(): void
    {
        $this->events = [];
        $this->start = hrtime(true);
    }

    public function record(string $label): void
    {
        $this->events[] = ['label' => $label];
    }

    public function finish(string $label, int $status, string $body): array
    {
        $ms = (hrtime(true) - $this->start) / 1e6;
        $events = $this->events;
        $this->events = [];
        $this->start = hrtime(true);

        return compact('label', 'ms', 'status', 'body', 'events');
    }
}
