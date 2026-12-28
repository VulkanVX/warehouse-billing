<?php

declare(strict_types=1);

use App\Billing\WeeklyRun;
use App\Shared\EurAmount;
use Symfony\Component\Process\Process;

/** The shared load lock admits one job. All financial data stays on weekly-db. */
final class WeeklyDemo
{
    private const BILL = ['php', 'artisan', 'invoices:generate', '--if-due', '--json'];
    private const PSQL = ['psql', '-X', '-v', 'ON_ERROR_STOP=1', '-v', 'clients=150000', '-v', 'orders=40', '-f'];

    private int $started;
    private string $database;
    private array $env;
    private PDO $db;
    private array $report = [
        'wallets_per_transaction' => WeeklyRun::WALLETS_PER_TRANSACTION,
        'state' => 'running', 'phase' => 'preparing', 'queued' => false, 'sent' => 0, 'total' => 10000,
        'orders' => 0, 'paid' => 0, 'ms' => 0, 'weekly_ms' => 0, 'verified' => false, 'overlap' => null,
    ];

    public function __construct(private PDO $admin, private string $id)
    {
        $this->started = hrtime(true);
        $this->database = 'weekly_'.$id;
        $this->env = ['DB_HOST' => 'weekly-db', 'DB_DATABASE' => $this->database];
    }

    public function run(): array
    {
        $cache = '/tmp/'.$this->database.'.php';
        $maintenance = new PDO('pgsql:host=weekly-db;dbname=postgres', 'presenter', getenv('DB_PASSWORD'));
        try {
            $this->publish();
            // The cluster is private to this project. Recover disk space even
            // if a previous demo container was killed before its finally block.
            $old = $maintenance->query("SELECT datname FROM pg_database WHERE datname ~ '^weekly_[0-9a-f]{32}$'");
            foreach ($old->fetchAll(PDO::FETCH_COLUMN) as $name) {
                $maintenance->exec("DROP DATABASE $name WITH (FORCE)");
            }
            $maintenance->exec("CREATE DATABASE $this->database");
            $this->db = new PDO('pgsql:host=weekly-db;dbname='.$this->database, 'presenter', getenv('DB_PASSWORD'));
            if (! $this->db->query("SELECT current_setting('fsync') = 'on'
                AND current_setting('synchronous_commit') = 'on' AND current_setting('full_page_writes') = 'on'
                AND current_setting('transaction_isolation') = 'read committed'")->fetchColumn()) {
                throw new RuntimeException('Unexpected database settings');
            }
            $this->command(['php', 'artisan', 'migrate', '--force', '--no-interaction']);
            $http = $this->env + ['APP_CONFIG_CACHE' => $cache];
            if (getenv('TPE_DEMO') === '1') {
                // This disk-backed database does not inherit the verified sandbox template.
                require_once __DIR__.'/../docker/verify-layout.php';
                verifyLeanLayout($this->db);
            } else {
                // Only Traditional's dedicated weekly listeners reuse a fixed database.
                $http['BILLING_REUSE_DB'] = '1';
            }
            // Migrations protect new installations by marking the current week
            // complete. Only this empty, disposable fixture needs the week due.
            $this->db->exec('DELETE FROM billing_runs');
            $this->command(['php', 'artisan', 'config:cache'], $http);

            $this->report['phase'] = 'seeding';
            $this->publish();
            $this->command([...self::PSQL, 'scripts/weekly-seed.sql']);
            $this->report['orders'] = (int) $this->db->query('SELECT count(*) FROM orders')->fetchColumn();
            if ($this->report['orders'] !== 6000000) {
                throw new RuntimeException('Incomplete fixture');
            }

            $measurements = LoadWorkers::withWorkers([8085, 8086, 8087, 8088], $http, fn () => $this->measure());
            $this->report['phase'] = 'verifying';
            $this->publish();
            $this->verify($measurements['bodies']);
            $this->publish();
            $this->report['latencies'] = $measurements['latencies'];
            $this->report['verified'] = true;
            $this->report['state'] = 'complete';
        } catch (WeeklyCancelled) {
            $this->report['state'] = 'stopped';
        } catch (Throwable $e) {
            $phase = $this->report['phase'];
            error_log('Weekly demo stopped during '.$phase.' at '.basename($e->getFile()).':'.$e->getLine().' ('.$e->getCode().')');
            $this->report['state'] = 'failed';
            $this->report['error'] = $this->report['overlap'] === false
                ? 'Weekly billing finished before all payments could be confirmed inside it. Overlap unverified.'
                : "Weekly run interrupted during $phase. Check Docker disk space and the demo logs.";
        } finally {
            unset($this->db);
            if (is_file($cache)) {
                unlink($cache);
            }
            $maintenance->exec("DROP DATABASE IF EXISTS $this->database WITH (FORCE)");
        }

        $this->report['phase'] = $this->report['state'];
        $this->report['elapsed_ms'] = self::elapsed($this->started);
        return $this->report;
    }

    /** Observe the lock held by WeeklyRun and count only committed, paid invoices. */
    private function observe(int $start): bool
    {
        $active = $this->db->query("SELECT EXISTS (SELECT FROM pg_locks
            WHERE locktype = 'advisory' AND classid = 0 AND objid = 7240800 AND objsubid = 1 AND granted
            AND database = (SELECT oid FROM pg_database WHERE datname = current_database()))")->fetchColumn();
        $this->report['paid'] = (int) $this->db->query('SELECT count(*) FROM invoices WHERE paid_at IS NOT NULL')->fetchColumn();
        $this->report['weekly_ms'] = self::elapsed($start);

        return $active && $this->report['paid'] > 0;
    }

    private function measure(): array
    {
        $this->report['phase'] = 'billing';
        $start = hrtime(true);
        $bill = $this->start(self::BILL);
        try {
            while (! $this->observe($start)) {
                if (! $bill->isRunning()) {
                    throw new RuntimeException('No active weekly command');
                }
                $this->publish();
                usleep(50_000);
            }

            $measurements = WeeklyPayments::run($this->id, function (array $stats) use ($start): void {
                foreach ($stats['examples'] as $kind => $op) {
                    $stats['examples'][$kind] = $this->report['examples'][$kind] ?? $this->withPosting($op);
                }
                // Send the slowest sample only when the measurement window closes.
                unset($stats['sample']);
                $this->report = array_replace($this->report, $stats);
                if (! $this->observe($start)) {
                    $this->report['overlap'] = false;
                    throw new RuntimeException('Weekly command ended early');
                }
                $this->publish();
            });
            $this->report['overlap'] = true;
            $this->report['sample'] = $this->withPosting($measurements['sample']);
            while ($bill->isRunning()) {
                $this->observe($start);
                $this->publish();
                usleep(300_000);
            }
            $this->observe($start);
            $summary = json_decode($bill->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            if (! $bill->isSuccessful() || $this->report['paid'] !== 150000 ||
                $summary != ['clients' => 150000, 'issued' => 150000, 'paid' => 150000,
                    'open' => 0, 'failed' => 0, 'collected' => '600000.00']) {
                throw new RuntimeException('Unexpected weekly totals');
            }
            $this->report['billing'] = $summary;
            return $measurements;
        } finally {
            $bill->stop(1);
        }
    }

    /** Read the committed entry rather than the wallet, which billing can change again. */
    private function withPosting(array $op): array
    {
        $client = json_decode($op['body'], true, flags: JSON_THROW_ON_ERROR)['client_id'];
        $q = $this->db->prepare("SELECT w.id, w.delta_cents, w.balance_after_cents, r.key, r.response_body
            FROM wallet_entries w JOIN request_receipts r ON r.client_id = w.client_id AND r.operation = w.kind
            WHERE w.client_id = ? AND r.key = ?");
        $q->execute([$client, "weekly-$client"]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (! $row || $row['response_body'] !== $op['body']) {
            throw new RuntimeException('Posted receipt missing');
        }
        $op['posting'] = [
            'entry' => $row['id'], 'key' => $row['key'],
            'before' => EurAmount::format($row['balance_after_cents'] - $row['delta_cents']),
            'after' => EurAmount::format($row['balance_after_cents']),
        ];

        return $op;
    }

    private function verify(array $bodies): void
    {
        $stored = $this->db->query('SELECT client_id, response_body FROM request_receipts');
        foreach ($stored as $receipt) {
            $client = $receipt['client_id'];
            if (($bodies[$client] ?? null) !== $receipt['response_body']) {
                throw new RuntimeException('Receipt mismatch');
            }
            unset($bodies[$client]);
        }
        if ($bodies || $this->report['sent'] !== 10000) {
            throw new RuntimeException('Missing receipts');
        }

        $this->command([...self::PSQL, 'scripts/weekly-verify.sql']);
        $this->command(['php', 'artisan', 'billing:reconcile']);
        if (trim($this->command(self::BILL)) !== '') {
            throw new RuntimeException('Weekly replay did work');
        }

        $this->report['totals'] = $this->db->query("SELECT
            (SELECT count(*) FROM request_receipts) AS receipts,
            (SELECT count(*) FROM wallet_entries WHERE kind IN ('charge','top-up')) AS entries,
            (SELECT count(*) FROM invoices) AS invoices,
            (SELECT (sum(total_cents) * 0.01)::text FROM invoices WHERE paid_at IS NOT NULL) AS collected,
            (SELECT (sum(balance_cents) * 0.01)::text FROM clients) AS balance")->fetch(PDO::FETCH_ASSOC)
            + ['orders' => $this->report['orders']];
    }

    private static function elapsed(int $start): float
    {
        return (hrtime(true) - $start) / 1e6;
    }

    private function publish(): void
    {
        $this->report['elapsed_ms'] = self::elapsed($this->started);
        $statement = $this->admin->prepare('UPDATE load_runs SET progress = ?, updated_at = now()
            WHERE id = ? RETURNING cancelled');
        $statement->execute([json_encode($this->report, JSON_THROW_ON_ERROR), $this->id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (! $row || $row['cancelled']) {
            throw new WeeklyCancelled();
        }
    }

    private function start(array $command, array $env = []): Process
    {
        if ($command[0] === 'psql') {
            $env = ['PGHOST' => 'weekly-db', 'PGUSER' => 'presenter', 'PGDATABASE' => $this->database,
                'PGPASSWORD' => getenv('DB_PASSWORD')];
        }
        $process = new Process(['setpriv', '--pdeathsig=TERM', ...$command], null, $env + $this->env);
        $process->setTimeout(null)->start();

        return $process;
    }

    private function command(array $command, array $env = []): string
    {
        $process = $this->start($command, $env);
        try {
            while ($process->isRunning()) {
                if ($this->report['phase'] === 'seeding') {
                    // IDs are consecutive, inserted in committed chunks on a fresh database.
                    $this->report['orders'] = (int) $this->db->query('SELECT max(id) FROM orders')->fetchColumn();
                }
                $this->publish();
                usleep(300_000);
            }
            if (! $process->isSuccessful()) {
                throw new RuntimeException('Demo command failed');
            }

            return $process->getOutput();
        } finally {
            $process->stop(1);
        }
    }
}

final class WeeklyCancelled extends RuntimeException {}
