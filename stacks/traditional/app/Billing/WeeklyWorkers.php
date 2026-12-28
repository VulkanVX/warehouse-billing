<?php

declare(strict_types=1);

namespace App\Billing;

use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;

/**
 * An optional bounded pool for already disjoint, ordered wallet groups.
 * The coordinator alone scans pages, retries busy IDs and writes the checkpoint.
 */
final class WeeklyWorkers
{
    private array $children = [];
    private bool $firstPage = true;
    public bool $shared = false;

    public function __construct(private readonly PDO $owner, private readonly int $lock) {}

    public static function directLinks(): bool
    {
        return getenv('TPE_WEEKLY') === '1' && PHP_SAPI === 'cli';
    }

    public static function enabled(): bool
    {
        return self::directLinks() && self::width() > 1 && function_exists('proc_open');
    }

    private static function width(): int
    {
        $width = getenv('TPE_WEEKLY_WORKERS');
        return $width === false || $width === '' ? 5 : min(5, max(1, (int) $width));
    }

    private function open(): void
    {
        if (DB::connection()->getPdo() !== $this->owner) {
            throw new RuntimeException('Lost the weekly session.');
        }
        // Keep a continuous lock. Other schedulers, including v1.5, always
        // request an exclusive lock. Children hold a share until they exit.
        $pid = (int) $this->owner->query('SELECT pg_backend_pid()')->fetchColumn();
        $this->owner->query("SELECT pg_advisory_lock_shared($this->lock)")->closeCursor();
        if (!$this->owner->query("SELECT pg_advisory_unlock($this->lock)")->fetchColumn()) {
            throw new RuntimeException('Missing scheduler lock.');
        }
        $this->shared = true;
        for ($i = 1; $i < self::width(); $i++) {
            $proc = proc_open([PHP_BINARY, base_path('docker/weekly-worker.php'), (string) $pid, (string) $this->lock],
                [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes, base_path());
            if (!is_resource($proc)) {
                throw new RuntimeException('Cannot start a weekly worker.');
            }
            $this->children[] = [$proc, ...$pipes];
        }
    }

    public function dispatch(array $groups, InvoiceBatch $billing, array &$summary, array &$busy): bool
    {
        // Small runs, sparse pages and pending-only retries stay serial.
        if ($this->firstPage || count($groups) < 2) {
            $this->firstPage = false;
            return false;
        }
        if (DB::connection()->getPdo() !== $this->owner) {
            throw new RuntimeException('Lost the weekly session.');
        }
        // One observation per candidate page. Keep the original single lane
        // while the resident HTTP service is busy. This hint affects only
        // concurrency, never which clients are billed or when they commit.
        if ($this->owner->query("SELECT EXISTS (SELECT FROM pg_stat_activity
            WHERE datname=current_database() AND application_name='warehouse-http'
            AND (state <> 'idle' OR state_change > statement_timestamp() - interval '100 milliseconds'))")->fetchColumn()) {
            return false;
        }
        if (!$this->children) {
            $this->open();
        }
        foreach (array_chunk($groups, self::width()) as $wave) {
            $local = array_pop($wave);
            foreach ($wave as $index => $ids) {
                $line = json_encode($ids, JSON_THROW_ON_ERROR)."\n";
                if (fwrite($this->children[$index][1], $line) !== strlen($line)) {
                    throw new RuntimeException('Weekly worker unavailable.');
                }
            }
            $billing->apply($local, $summary, $busy);
            foreach ($wave as $index => $ids) {
                $read = [$this->children[$index][2]];
                $write = $except = null;
                if (stream_select($read, $write, $except, 90) !== 1) {
                    throw new RuntimeException('Weekly worker timed out. Leave the week pending.');
                }
                $line = fgets($this->children[$index][2], 65536);
                if ($line === false) {
                    throw new RuntimeException('Group outcome unknown. Leave the week pending.');
                }
                $part = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                if ($part['ids'] !== $ids) {
                    throw new RuntimeException('Mismatched weekly reply.');
                }
                foreach (['issued', 'paid', 'open'] as $field) {
                    $summary[$field] += $part[$field];
                }
                $summary['collected'] = bcadd($summary['collected'], $part['collected'], 2);
                $summary['errors'] += $part['errors'];
                array_push($busy, ...$part['busy']);
            }
        }
        return true;
    }

    public function finish(): void
    {
        while ($child = array_pop($this->children)) {
            [$proc, $in, $out] = $child;
            fclose($in);
            fclose($out);
            if (proc_close($proc) !== 0) {
                throw new RuntimeException('Weekly worker stopped unexpectedly.');
            }
        }
    }

    public function abort(): void
    {
        while ($child = array_pop($this->children)) {
            [$proc, $in, $out] = $child;
            proc_terminate($proc);
            fclose($in);
            fclose($out);
            proc_close($proc);
        }
    }

    public static function serve(int $parent, int $lock): void
    {
        $pdo = DB::connection()->getPdo();
        if (!$pdo->query("SELECT pg_try_advisory_lock_shared($lock)")->fetchColumn()
            || !$pdo->query("SELECT EXISTS (SELECT FROM pg_locks WHERE locktype='advisory'
                AND database=(SELECT oid FROM pg_database WHERE datname=current_database())
                AND classid=0 AND objid=$lock AND objsubid=1 AND pid=$parent AND mode='ShareLock' AND granted)")->fetchColumn()) {
            throw new RuntimeException('Missing weekly coordinator.');
        }
        $billing = app(InvoiceBatch::class)->scheduled($pdo);
        while (($line = fgets(STDIN)) !== false) {
            $ids = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            if (!is_array($ids) || !$ids || count($ids) > WeeklyRun::WALLETS_PER_TRANSACTION
                || array_filter($ids, static fn ($id) => !is_int($id) || $id <= 0)) {
                throw new RuntimeException('Invalid weekly group.');
            }
            $part = ['ids' => $ids, 'issued' => 0, 'paid' => 0, 'open' => 0, 'collected' => '0.00', 'errors' => []];
            $busy = [];
            $billing->apply($ids, $part, $busy);
            $part['busy'] = $busy;
            echo json_encode($part, JSON_THROW_ON_ERROR), "\n";
            fflush(STDOUT);
        }
    }
}
