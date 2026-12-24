<?php

declare(strict_types=1);

use App\Shared\EurAmount;
use Illuminate\Support\Facades\DB;

/** Runs only on a separate clone. The browser never holds the full payment history. */
final class LoadTest
{
    public static function start(string $id, string $kind, int $count): void
    {
        if (! in_array($kind, ['mixed', 'wallet', 'repeat'], true) || ! in_array($count, [100, 1000, 10000], true)) {
            throw new InvalidArgumentException();
        }
        $db = new PDO('pgsql:host=sandbox;dbname=demo_'.$id, 'presenter', getenv('DB_PASSWORD'));
        $db->exec(<<<'SQL'
            CREATE TABLE demo_load (kind text, total int, sent int DEFAULT 0);
            INSERT INTO clients (name, balance_cents)
            SELECT 'Test ' || n, 10000 FROM generate_series(1,100) AS n;
            INSERT INTO wallet_entries (client_id, kind, delta_cents, balance_after_cents)
            SELECT id, 'opening', balance_cents, balance_cents FROM clients;
            SQL);
        $db->prepare('INSERT INTO demo_load (kind, total) VALUES (?, ?)')->execute([$kind, $count]);
    }

    private static function payment(string $kind, int $n): array
    {
        $intent = $kind === 'repeat' ? intdiv($n, 2) : $n;
        $client = $kind === 'wallet' ? 1 : $intent % 100 + 1;
        $debit = $kind === 'wallet' || ($kind === 'mixed' && ($n + intdiv($n, 100)) % 2 === 1);
        $operation = $debit ? 'charge' : 'top-up';

        return ['method' => 'POST', 'path' => "/clients/$client/$operation",
            'key' => "load-$intent", 'body' => '{"amount":"0.01"}'];
    }

    public static function batch(string $id): array
    {
        if (! DB::scalar("SELECT to_regclass('demo_load') IS NOT NULL")) {
            throw new InvalidArgumentException();
        }
        $run = DB::table('demo_load')->first();
        $total = $run->total;
        $sent = $run->sent;
        if ($sent >= $total) {
            throw new InvalidArgumentException();
        }
        $latencies = [];
        $sample = null;
        $start = hrtime(true);
        $end = min($total, $sent + 100);
        for (; $sent < $end; $sent += 2) {
            $trace = [];
            Payments::dispatch($id, [
                self::payment($run->kind, $sent),
                self::payment($run->kind, $sent + 1),
            ], $trace);
            foreach ($trace as $op) {
                if ($op['status'] !== 200) {
                    throw new RuntimeException('Unexpected payment response.');
                }
                $latencies[] = round($op['ms'], 3);
                if ($sample === null || $sample['ms'] < $op['ms']) {
                    $sample = $op;
                }
            }
        }
        $ms = (hrtime(true) - $start) / 1e6;
        $receipts = DB::table('request_receipts')->count();
        $entries = DB::table('wallet_entries')->where('kind', '!=', 'opening')->count();
        $cents = (int) DB::table('clients')->sum('balance_cents');
        $balance = EurAmount::format($cents);
        $expected = $run->kind === 'repeat' ? intdiv($sent, 2) : $sent;
        $delta = match ($run->kind) {
            'wallet' => -$sent,
            'repeat' => $expected,
            'mixed' => 0,
        };
        $verified = $sent === $total;
        if ($receipts !== $expected || $entries !== $expected || $cents !== 1000000 + $delta
            || ($verified && DB::select(file_get_contents(database_path('reconcile.sql'))))) {
            throw new RuntimeException('Unexpected payment totals.');
        }
        DB::table('demo_load')->update(['sent' => $sent]);
        $totals = compact('receipts', 'entries', 'balance', 'verified');

        return compact('sent', 'total', 'ms', 'latencies', 'totals', 'sample');
    }
}
