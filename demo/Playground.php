<?php

declare(strict_types=1);

use App\Billing\WeeklyRun;
use App\Shared\ClientTransaction;
use App\Shared\EurAmount;
use App\Wallet\Wallet;
use App\Wallet\WalletWriter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class Playground
{
    private array $state;
    private array $trace = [];
    private array $log = [];
    private Trace $events;

    public function __construct(private string $id) {}

    public function play(array $a): array
    {
        $db = DB::connection()->getPdo();
        $start = hrtime(true);
        $this->events = new Trace();
        Log::listen(function ($entry) {
            if (str_starts_with($entry->message, 'Client ')) {
                $this->log[] = $entry->message;
            }
        });
        if ($a['do'] === 'setup') {
            $this->setup($db, $a);
            $reply = ['ok' => true];
        } else {
            $this->state = json_decode($db->query('SELECT state FROM demo_controls')->fetchColumn(), true);
            $reply = $this->act($db, $a);
        }
        $ms = (hrtime(true) - $start) / 1e6;
        $db->prepare('UPDATE demo_controls SET state = ?')->execute([json_encode($this->state)]);
        $state = $this->snapshot($db) + $this->state + ['billing' => ['day' => 1, 'hour' => 8]];

        return compact('state', 'reply', 'ms') + ['trace' => $this->trace];
    }

    private function setup(PDO $db, array $a): void
    {
        $this->state = [
            'clock' => '2027-01-04 07:55',
            'faults' => ['crash' => false, 'service' => false, 'database' => false, 'locks' => []],
        ];
        CarbonImmutable::setTestNow(CarbonImmutable::parse($this->state['clock'], 'Europe/Vilnius'));
        // CASCADE also resets TPE's invoice_lines via its invoice foreign key.
        // The orders trigger clears arrival_hints in the same reset.
        $db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS demo_controls (state text);
            TRUNCATE demo_controls, clients, orders, invoices, wallet_entries, request_receipts,
                seed_markers, billing_runs RESTART IDENTITY CASCADE;
            INSERT INTO demo_controls DEFAULT VALUES;
            CREATE SEQUENCE IF NOT EXISTS crash_calls;
            CREATE OR REPLACE FUNCTION crash_once() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF nextval('crash_calls') = 1 THEN
                    PERFORM pg_terminate_backend(pg_backend_pid());
                    PERFORM pg_sleep(1);
                END IF;
                RETURN NEW;
            END $$;
            SELECT setval('crash_calls', 1);
            CREATE OR REPLACE TRIGGER crash_demo AFTER INSERT ON wallet_entries
                FOR EACH ROW EXECUTE FUNCTION crash_once();
            CREATE OR REPLACE TRIGGER crash_demo AFTER INSERT ON invoices
                FOR EACH ROW EXECUTE FUNCTION crash_once();
            SQL);
        if ($a['example'] ?? false) {
            Artisan::call('db:seed', ['--force' => true]);
        } else {
            if (count($a['clients']) > 40) {
                throw new InvalidArgumentException();
            }
            foreach ($a['clients'] as [$name, $opening, $orders]) {
                $id = $this->client($name, (int) $opening);
                foreach ($orders as [$status, $amount]) {
                    DB::table('orders')->insert(['client_id' => $id, 'status' => $status, 'amount_cents' => $amount]);
                }
            }
        }
        DB::table('billing_runs')->insert(['due_at' => WeeklyRun::dueAt()->toIso8601String(), 'pending' => '[]']);
        $this->trace[] = $this->events->finish('Reset and seed the session database', 0, 'Ready');
    }

    private function client(string $name, int $opening): int
    {
        $id = DB::table('clients')->insertGetId(['name' => $name]);
        if ($opening > 0) {
            app(ClientTransaction::class)->run($id, fn (Wallet $wallet) => app(WalletWriter::class)->open($wallet, $opening));
        }

        return $id;
    }

    private function act(PDO $db, array $a): array
    {
        $what = $a['do'];
        $f = &$this->state['faults'];
        if ($what === 'fault') {
            if ($a['name'] === 'lock') {
                $f['locks'] = $a['on'] ? [...$f['locks'], (int) $a['client']]
                    : array_values(array_diff($f['locks'], [$a['client']]));
            } elseif (in_array($a['name'], ['database', 'service', 'crash'], true)) {
                $f[$a['name']] = (bool) $a['on'];
            } else {
                throw new InvalidArgumentException();
            }

            return ['ok' => true];
        }
        if (! in_array($what, ['http', 'twice', 'books', 'bill', 'time'], true)) {
            return $f['database'] ? ['refused' => 'Database unavailable'] : $this->fixture($a);
        }
        if ($f['service'] && $what !== 'time') {
            return match ($what) {
                'http' => ['http' => null],
                'twice' => ['replies' => [['http' => null], ['http' => null]]],
                default => ['refused' => 'Service paused'],
            };
        }
        // Keep the observer connected. The outage switch makes only application connections fail.
        $target = $f['database'] ? str_repeat('0', 32) : $this->id;
        if ($f['locks']) {
            config(['database.connections.holder' => config('database.connections.pgsql')]);
            $holder = DB::connection('holder');
            $holder->beginTransaction();
            $holder->table('clients')->whereIn('id', $f['locks'])->lockForUpdate()->get();
        }
        DB::purge();
        config(['database.connections.pgsql.database' => 'demo_'.$target]);
        if ($f['crash']) {
            $db->exec("SELECT setval('crash_calls', 1, false)");
        }
        try {
            $reply = match ($what) {
                'http', 'twice' => Payments::send($target, $a, $this->trace, ! $f['database'] && ! $f['locks']),
                'bill' => $this->bill(false),
                'books' => $f['database'] ? ['refused' => 'Database unavailable'] : $this->books(),
                'time' => $this->advance($a['to']),
            };
        } finally {
            if (isset($holder)) {
                $holder->rollBack();
            }
            if ($f['crash']) {
                // A sequence increment survives the rollback. Confirm which session actually failed.
                if ($db->query('SELECT is_called FROM crash_calls')->fetchColumn()) {
                    $f['crash'] = false;
                    $this->trace[] = ['label' => 'Injected connection loss', 'events' => [
                        ['label' => 'PostgreSQL terminated a writer mid-save. Its open transaction rolled back.'],
                    ]];
                }
                $db->exec("SELECT setval('crash_calls', 1)");
            }
        }

        return $reply;
    }

    private function bill(bool $weekly): ?array
    {
        $this->log = [];
        $args = ['--json' => true, '--if-due' => $weekly];
        $status = Artisan::call('invoices:generate', $args);
        $body = trim(Artisan::output());
        $this->trace[] = $this->events->finish('php artisan invoices:generate --json'.($weekly ? ' --if-due' : ''), $status, $body);

        return $body === '' ? null : ['summary' => json_decode($body, true, flags: JSON_THROW_ON_ERROR), 'log' => $this->log];
    }

    private function books(): array
    {
        $status = Artisan::call('billing:reconcile');
        $this->trace[] = $this->events->finish('php artisan billing:reconcile', $status, Artisan::output());
        $bad = $status ? DB::select(file_get_contents(database_path('reconcile.sql'))) : [];

        return ['violations' => array_map(fn ($r) => [$r->violation, $r->client_id, $r->record_id], $bad)];
    }

    private function advance(string $to): array
    {
        $previous = $this->state['clock'];
        $end = CarbonImmutable::createFromFormat('!Y-m-d H:i', $to, 'Europe/Vilnius');
        if ($to <= $previous || $end->format('Y-m-d H:i') !== $to) {
            return ['refused' => 'Choose a later local time'];
        }
        $this->state['clock'] = $to;
        if ($this->state['faults']['service']) {
            return ['runs' => []];
        }

        // A demo clock jump asks the real weekly command once at the destination.
        CarbonImmutable::setTestNow($end);
        $summary = $this->bill(true);
        $runs = $summary ? [['at' => $to] + $summary] : [];
        $night = CarbonImmutable::parse($previous, 'Europe/Vilnius')->setTime(3, 0);
        if ($night->format('Y-m-d H:i') <= $previous) {
            $night = $night->addDay();
        }
        if (! $this->state['faults']['database'] && $night <= $end && ! isset($summary['summary']['complete'])) {
            $books = $this->books();
            if ($books['violations']) {
                $runs[] = ['at' => $to] + $books;
            }
        }

        return ['runs' => $runs];
    }

    private function fixture(array $a): array
    {
        $what = $a['do'];
        try {
            DB::transaction(function () use ($a, $what) {
                switch ($what) {
                    case 'order':
                        DB::table('orders')->insert(['client_id' => $a['client'], 'status' => $a['status'],
                            'amount_cents' => EurAmount::parse($a['amount'])]);
                        break;
                    case 'status':
                        DB::table('orders')->where('id', $a['order'])->update(['status' => $a['status']]);
                        break;
                    case 'remove':
                        DB::table('orders')->where('id', $a['order'])->delete();
                        break;
                    case 'client':
                        $this->client($a['name'], preg_match('/\A0+(\.0{1,2})?\z/', $a['opening']) ? 0 : EurAmount::parse($a['opening']));
                        break;
                    case 'delete':
                        DB::table('orders')->where('client_id', $a['client'])->delete();
                        DB::table('clients')->where('id', $a['client'])->delete();
                        break;
                    case 'tamper':
                        DB::table('clients')->where('id', $a['client'])->update(['balance_cents' => EurAmount::parse($a['balance'])]);
                        break;
                    default:
                        throw new InvalidArgumentException();
                }
            });
            $reply = ['ok' => true];
        } catch (PDOException|InvalidArgumentException $e) {
            $reply = ['refused' => $e instanceof PDOException ? 'PostgreSQL rejected this change' : 'Invalid input'];
        }
        $this->trace[] = $this->events->finish('Warehouse fixture · '.$what, isset($reply['ok']) ? 0 : 1, json_encode($reply));

        return $reply;
    }

    /** Keep bigint cents as strings through the browser's JSON parser. */
    private function snapshot(PDO $db): array
    {
        $read = fn ($sql) => $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        $db->exec("SET TIME ZONE 'Europe/Vilnius'");
        $runs = $read("SELECT to_char(due_at, 'YYYY-MM-DD HH24:MI') AS due_at, pending FROM billing_runs ORDER BY due_at");
        foreach ($runs as &$run) {
            $run['pending'] = json_decode($run['pending']);
        }

        return [
            'billing_runs' => $runs,
            'clients' => $read('SELECT id, name, balance_cents::text FROM clients ORDER BY id'),
            'orders' => $read('SELECT id, client_id, amount_cents::text, status, invoice_id FROM orders ORDER BY id'),
            'invoices' => $read('SELECT id, client_id, number, issued_at, total_cents::text, paid_at FROM invoices ORDER BY id'),
            'wallet_entries' => $read('SELECT id, client_id, kind, delta_cents::text, balance_after_cents::text,
                invoice_id, created_at FROM wallet_entries ORDER BY id'),
            'request_receipts' => $read('SELECT client_id, key, operation, amount_cents::text, status, response_body,
                created_at FROM request_receipts ORDER BY created_at, client_id, key'),
        ];
    }
}
