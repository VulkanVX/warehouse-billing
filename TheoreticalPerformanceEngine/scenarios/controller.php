<?php
declare(strict_types=1);

// CLI-only bridge for the synthetic Compose lab. No listening socket or new HTTP route.
use Illuminate\Database\Connectors\PostgresConnector;
use Illuminate\Support\Facades\DB;

if (PHP_SAPI !== 'cli' || getenv('DB_HOST') !== 'db' || getenv('DB_DATABASE') !== 'warehouse') {
    throw new RuntimeException('Run inside the disposable app container only.');
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

// Playground normally switches from its observer connection to demo_<session>.
// In the isolated stack all the tested HTTP servers already share warehouse.
$app->bind('db.connector.pgsql', static fn () => new class extends PostgresConnector {
    public function connect(array $config): PDO
    {
        if (in_array($config['database'], ['demo_'.str_repeat('1', 32), 'demo_'.str_repeat('0', 32)], true)) {
            $config['database'] = 'warehouse';
        }
        return parent::connect($config);
    }
});
require 'demo/Trace.php';
require 'demo/Playground.php';

// Substitute only demo/Payments.php's private HTTP destination. Python dispatches
// the request to A, the shared-core runtime or the candidate on the same host.
final class Payments
{
    public static function send(string $database, array $step, array &$trace, bool $gate): array
    {
        $unavailable = $database === str_repeat('0', 32);
        if ($unavailable) {
            DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION tpe.unavailable() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'Injected unavailable writer' USING ERRCODE = '57P03';
            END $$;
            CREATE TRIGGER tpe_unavailable BEFORE INSERT ON wallet_entries
                FOR EACH ROW EXECUTE FUNCTION tpe.unavailable();
            SQL);
        }
        try {
            $hold = $gate && $step['do'] === 'twice';
            $waiting = 0;
            if ($hold) {
                $pdo = DB::connection()->getPdo();
                $pdo->beginTransaction();
            }
            try {
                if ($hold) {
                    $pdo->prepare('SELECT id FROM clients WHERE id = ? FOR NO KEY UPDATE')
                        ->execute([$step['client']]);
                }
                echo json_encode(['dispatch' => $step], JSON_THROW_ON_ERROR), "\n";
                fflush(STDOUT);
                if ($hold) {
                    // Same witness as demo/Payments.php: let both writers reach the
                    // actual wallet lock, then release it before reading HTTP results.
                    $deadline = hrtime(true) + 2_500_000_000;
                    do {
                        usleep(1_000);
                        $pdo->query('SELECT pg_stat_clear_snapshot()');
                        $waiting = (int) $pdo->query("SELECT count(*) FROM pg_stat_activity
                            WHERE datname = current_database() AND wait_event_type = 'Lock'")->fetchColumn();
                    } while ($waiting < 2 && hrtime(true) < $deadline);
                }
            } finally {
                if ($hold) {
                    $pdo->rollBack();
                }
            }
            $reply = json_decode((string) fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
            if ($hold) {
                $reply['waiting_writers'] = $waiting;
            }
            return $reply;
        } finally {
            if ($unavailable) {
                DB::unprepared('DROP TRIGGER tpe_unavailable ON wallet_entries; DROP FUNCTION tpe.unavailable()');
            }
        }
    }
}

while (($line = fgets(STDIN)) !== false) {
    $action = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
    $answer = (new Playground(str_repeat('1', 32)))->play($action);
    unset($answer['trace'], $answer['ms']);
    echo json_encode($answer, JSON_THROW_ON_ERROR), "\n";
    fflush(STDOUT);
    DB::purge('holder');
    DB::purge('pgsql');
}
