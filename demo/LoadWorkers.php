<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

/** Two permanent listeners serve the playground. Only High load owns the extra sockets. */
final class LoadWorkers
{
    public const int COUNT = 4;

    public static function run(PDO $admin, string $id): void
    {
        $weekly = (LoadTest::progress($admin, $id)['phase'] ?? null) === 'queued';
        // All tabs share one demo container. The lock belongs to this runner's
        // connection to the sandbox maintenance database, never to a wallet.
        $heartbeat = $admin->prepare('UPDATE load_runs SET updated_at = now() WHERE id = ? RETURNING cancelled');
        while (true) {
            $heartbeat->execute([$id]);
            $row = $heartbeat->fetch(PDO::FETCH_ASSOC);
            if (! $row) {
                return;
            }
            if ($row['cancelled']) {
                $report = array_replace(LoadTest::progress($admin, $id), [
                    'state' => 'stopped', 'queued' => false, 'latencies' => [], 'sample' => null,
                    'worker_counts' => array_fill(0, self::COUNT, 0),
                ]);
                if ($weekly) {
                    $report['phase'] = 'stopped';
                }
                break;
            }
            if ($admin->query('SELECT pg_try_advisory_lock(8083, 8084)')->fetchColumn()) {
                if ($weekly) {
                    require 'demo/WeeklyPayments.php';
                    require 'demo/WeeklyDemo.php';
                    $report = (new WeeklyDemo($admin, $id))->run();
                } else {
                    $cache = getenv('DEMO_HTTP_CONFIG');
                    $env = $cache ? ['APP_CONFIG_CACHE' => $cache] : [];
                    $report = self::withWorkers([8083, 8084], $env, fn () => LoadTest::run($admin, $id));
                }
                break;
            }
            usleep(250_000);
        }

        // Publish the terminal state only after all temporary listeners exit.
        if ($report) {
            $admin->prepare('UPDATE load_runs SET progress = ?, updated_at = now() WHERE id = ?')
                ->execute([json_encode($report, JSON_THROW_ON_ERROR), $id]);
        }
        // The CLI script now exits and PostgreSQL releases the session lock.
    }

    public static function withWorkers(array $ports, array $environment, callable $work): array
    {
        $children = [];
        $options = isset($environment['BILLING_REUSE_DB'])
            ? ['-d', 'opcache.enable_cli=1', '-d', 'opcache.validate_timestamps=0'] : [];
        try {
            foreach ($ports as $port) {
                // Linux also sends TERM if the parent is killed before finally runs.
                $optimized = getenv('TPE_DEMO') === '1';
                $args = $optimized
                    ? ['-d', 'opcache.enable_cli=1', '-d', 'opcache.validate_timestamps=0', '/opt/tpe-runtime/worker.php', 'start']
                    : [...$options, '-S', "127.0.0.1:$port", 'demo/api.php'];
                $env = $optimized ? ['TPE_DEMO_PORT' => (string) $port, 'APP_RUNNING_IN_CONSOLE' => 'false'] + $environment : $environment;
                $worker = new Process(['setpriv', '--pdeathsig=TERM', PHP_BINARY,
                    '-d', 'display_errors=0', ...$args], null, $env);
                $worker->disableOutput()->setTimeout(null)->start();
                $children[$port] = $worker;
            }

            $deadline = hrtime(true) + 5_000_000_000;
            foreach ($children as $port => $worker) {
                while (! ($socket = @fsockopen('127.0.0.1', $port, timeout: 0.1))) {
                    if (! $worker->isRunning() || hrtime(true) >= $deadline) {
                        throw new RuntimeException('High load worker unavailable.');
                    }
                    usleep(10_000);
                }
                fclose($socket);
            }

            return $work();
        } finally {
            foreach ($children as $worker) {
                $worker->stop(1);
            }
        }
    }
}
