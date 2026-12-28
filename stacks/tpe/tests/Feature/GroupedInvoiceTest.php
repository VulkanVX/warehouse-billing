<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Accounts\TopUp;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class GroupedInvoiceTest extends TestCase
{
    /** A nested call rolls back to a savepoint. Rejection must occur before commit. */
    private function reject(string $state, Closure $write): void
    {
        try {
            DB::transaction(function () use ($write) {
                $write();
                self::fail('PostgreSQL accepted an invalid invoice change.');
            });
        } catch (QueryException $error) {
            self::assertSame($state, (string) $error->getCode(), $error->getMessage());
        }
    }

    public static function guards(): iterable
    {
        yield 'general import' => ['off'];
        yield 'scheduled linking' => ['on'];
    }

    #[DataProvider('guards')]
    public function test_a_valid_group_cannot_hide_a_missing_or_foreign_invoice_in_the_same_statement(string $mode): void
    {
        $owner = $this->client();
        $other = $this->client();
        $first = $this->order($owner, 100);
        $extra = $this->order($other, 100);

        // The valid subset alone matches the header. An inner join that silently
        // drops a bad owner or a missing header would incorrectly accept it.
        foreach (['-1', 'header.id'] as $target) {
            $this->reject('23503', function () use ($owner, $mode, $target, $first, $extra) {
                DB::statement("SET LOCAL tpe.guard_keys = '$mode'");
                DB::statement(<<<SQL
                    WITH header AS (
                        INSERT INTO invoices (client_id, total_cents) VALUES (?, 100) RETURNING id
                    )
                    UPDATE orders o SET invoice_id = CASE WHEN o.id = ? THEN header.id ELSE $target END
                    FROM header WHERE o.id IN (?, ?)
                    SQL, [$owner, $first, $first, $extra]);
            });
            $this->assertDatabaseCount('invoices', 0);
            $this->assertDatabaseCount('invoice_lines', 0);
            self::assertSame(2, DB::table('orders')->whereNull('invoice_id')->count());
        }
    }

    #[DataProvider('guards')]
    public function test_failed_statement_rolls_back_every_group_and_can_be_retried_in_the_same_transaction(string $mode): void
    {
        $a = $this->client();
        $b = $this->client();
        $first = $this->order($a, 100);
        $second = $this->order($b, 199);
        DB::transaction(function () use ($a, $b, $first, $second, $mode) {
            DB::statement("SET LOCAL tpe.guard_keys = '$mode'");
            $left = DB::table('invoices')->insertGetId(['client_id' => $a, 'total_cents' => 100]);
            $right = DB::table('invoices')->insertGetId(['client_id' => $b, 'total_cents' => 200]);
            $attach = fn () => DB::update('UPDATE orders SET invoice_id = CASE WHEN id = ? THEN ?::bigint ELSE ?::bigint END
                WHERE id IN (?, ?)', [$first, $left, $right, $first, $second]);
            $this->reject('23514', $attach);
            $this->assertDatabaseCount('invoice_lines', 0);
            self::assertSame(2, DB::table('orders')->whereNull('invoice_id')->count());

            DB::table('orders')->where('id', $second)->update(['amount_cents' => 200]);
            self::assertSame(2, $attach());
            DB::statement('SET CONSTRAINTS require_invoice_orders IMMEDIATE');
            $this->assertDatabaseHas('invoice_lines', ['invoice_id' => $left, 'client_id' => $a, 'order_ids' => '{'.$first.'}']);
            $this->assertDatabaseHas('invoice_lines', ['invoice_id' => $right, 'client_id' => $b, 'order_ids' => '{'.$second.'}']);
        });
    }

    public function test_forcing_immediate_validation_rejects_an_empty_header(): void
    {
        $id = $this->client();
        $this->reject('23514', function () use ($id) {
            DB::table('invoices')->insert(['client_id' => $id, 'total_cents' => 100]);
            DB::statement('SET CONSTRAINTS require_invoice_orders IMMEDIATE');
        });
        $this->assertDatabaseCount('invoices', 0);
    }

    public function test_mixed_upsert_checks_both_owners_and_keeps_one_exact_list(): void
    {
        $client = $this->client();
        $foreign = $this->client();
        // The UPDATE part is complete by itself in the rejected attempt.
        // Check the foreign INSERT independently of trigger firing order.
        $existing = $this->order($client, 300);
        DB::transaction(function () use ($client, $foreign, $existing) {
            DB::statement("SET LOCAL tpe.guard_keys = 'off'");
            $invoice = DB::table('invoices')->insertGetId(['client_id' => $client, 'total_cents' => 300]);
            $upsert = fn (int $owner) => DB::statement(<<<'SQL'
                INSERT INTO orders (id, client_id, status, amount_cents, invoice_id)
                VALUES (?, ?, 'arrived', 100, ?), (100, ?, 'arrived', 200, ?)
                ON CONFLICT (id) DO UPDATE SET invoice_id = EXCLUDED.invoice_id
                SQL, [$existing, $client, $invoice, $owner, $invoice]);
            $this->reject('23503', fn () => $upsert($foreign));
            $this->assertDatabaseCount('orders', 1);
            $this->assertDatabaseHas('orders', ['id' => $existing, 'amount_cents' => 300, 'invoice_id' => null]);
            $this->assertDatabaseCount('invoice_lines', 0);
            DB::table('orders')->where('id', $existing)->update(['amount_cents' => 100]);
            $upsert($client);
            DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
            $this->assertDatabaseCount('invoice_lines', 1);
            $this->assertDatabaseHas('invoice_lines', [
                'invoice_id' => $invoice, 'client_id' => $client, 'order_ids' => '{'.$existing.',100}',
            ]);
        });
    }

    public function test_truncate_cascade_cannot_orphan_billed_orders_but_complete_reset_works(): void
    {
        $client = $this->client(100);
        $order = $this->order($client, 100);
        $this->artisan('invoices:generate')->assertSuccessful();
        $invoice = DB::table('invoices')->sole()->id;
        $this->reject('0A000', fn () => DB::statement('TRUNCATE invoices'));
        foreach ([
            'TRUNCATE invoices CASCADE',
            'TRUNCATE invoices, wallet_entries, invoice_lines',
            'TRUNCATE orders, invoice_lines',
        ] as $sql) {
            $this->reject('23514', fn () => DB::statement($sql));
            $this->assertDatabaseHas('orders', ['id' => $order, 'invoice_id' => $invoice]);
            $this->assertDatabaseHas('invoice_lines', ['client_id' => $client, 'invoice_id' => $invoice]);
            $this->assertDatabaseCount('invoices', 1);
            $this->assertDatabaseCount('wallet_entries', 2);
        }

        DB::statement('TRUNCATE clients, invoices, invoice_lines, orders, wallet_entries, request_receipts RESTART IDENTITY');
        foreach (['clients', 'invoices', 'orders', 'invoice_lines', 'arrival_hints', 'wallet_entries'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
    }

    public static function partialResets(): iterable
    {
        yield 'invoice cascade' => ['TRUNCATE invoices CASCADE'];
        yield 'orders only' => ['TRUNCATE orders'];
        yield 'line lists only' => ['TRUNCATE invoice_lines'];
    }

    #[DataProvider('partialResets')]
    public function test_stale_snapshot_cannot_truncate_an_invoice_committed_by_another_session(string $sql): void
    {
        $client = $this->client(500);
        $order = $this->order($client, 300);
        config(['database.connections.stale_reset' => config('database.connections.pgsql')]);
        $stale = DB::connection('stale_reset');
        try {
            self::assertSame('warehouse_test', $stale->scalar('SELECT current_database()'));
            self::assertNotSame(DB::connection()->getPdo(), $stale->getPdo());
            $stale->transaction(function () use ($stale, $sql) {
                $stale->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
                $stale->statement("SET LOCAL lock_timeout = '2s'");
                // Pin A's view before B issues and pays the first invoice. Reading
                // any warehouse table here would retain a lock outside the savepoint.
                $snapshot = $stale->scalar('SELECT txid_current_snapshot()::text');
                $this->artisan('invoices:generate')->assertSuccessful();
                self::assertSame(0, DB::transactionLevel());
                self::assertSame($snapshot, $stale->scalar('SELECT txid_current_snapshot()::text'));
                try {
                    $stale->transaction(fn () => $stale->statement($sql));
                    self::fail('A stale snapshot allowed a partial invoice reset.');
                } catch (QueryException $error) {
                    self::assertSame('23514', (string) $error->getCode(), $error->getMessage());
                }
            });
            self::assertSame(0, $stale->transactionLevel());
        } finally {
            DB::purge('stale_reset');
        }

        $invoice = DB::table('invoices')->sole();
        self::assertNotNull($invoice->paid_at);
        $this->assertDatabaseHas('clients', ['id' => $client, 'balance_cents' => 200]);
        $this->assertDatabaseHas('orders', ['id' => $order, 'client_id' => $client, 'invoice_id' => $invoice->id]);
        $this->assertDatabaseHas('invoice_lines', [
            'invoice_id' => $invoice->id, 'client_id' => $client, 'order_ids' => '{'.$order.'}',
        ]);
        $this->assertDatabaseHas('wallet_entries', [
            'invoice_id' => $invoice->id, 'client_id' => $client, 'delta_cents' => -300, 'balance_after_cents' => 200,
        ]);
        $this->assertDatabaseCount('wallet_entries', 2);
    }

    public function test_concurrent_late_attachment_cannot_change_a_settled_invoice(): void
    {
        $client = $this->client();
        $original = $this->order($client, 300);
        $this->artisan('invoices:generate')->assertSuccessful();
        $invoice = DB::table('invoices')->sole()->id;
        $late = $this->order($client, 300);

        // Start a real second session while the invoice is open. The parent
        // holds the order row until the credit and payment have committed.
        $code = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            $pdo = $app['db']->connection()->getPdo();
            if (!$app->environment('testing') || $pdo->query('SELECT current_database()')->fetchColumn() !== 'warehouse_test') {
                exit(2);
            }
            $pdo->exec("SET tpe.guard_keys = 'on'");
            try {
                $pdo->prepare('UPDATE orders SET invoice_id = ? WHERE id = ?')->execute([$argv[1], $argv[2]]);
                exit(3);
            } catch (PDOException $error) {
                echo $error->getCode();
            }
            PHP;
        $worker = new Process([PHP_BINARY, '-r', $code, '--', (string) $invoice, (string) $late], base_path(),
            ['APP_ENV' => 'testing', 'DB_DATABASE' => 'warehouse_test', 'LOG_CHANNEL' => 'null'], timeout: 20);
        try {
            DB::transaction(function () use ($worker, $late, $client) {
                DB::select('SELECT id FROM orders WHERE id = ? FOR UPDATE', [$late]);
                $worker->start();
                do {
                    $worker->checkTimeout();
                    if (DB::scalar('SELECT EXISTS (
                        SELECT FROM pg_locks WHERE NOT granted AND pg_backend_pid() = ANY(pg_blocking_pids(pid))
                    )')) {
                        self::assertSame(200, app(TopUp::class)->execute($client, 300, 'settle-race')->status);
                        return;
                    }
                    usleep(5000);
                } while ($worker->isRunning());
                self::fail('The second session never reached the locked order. '.$worker->getErrorOutput());
            });
            self::assertSame(0, $worker->wait(), $worker->getErrorOutput());
            self::assertSame('23514', $worker->getOutput());
        } finally {
            if ($worker->isRunning()) {
                $worker->stop();
            }
        }

        $this->assertDatabaseHas('orders', ['id' => $late, 'invoice_id' => null]);
        $this->assertDatabaseHas('invoice_lines', ['invoice_id' => $invoice, 'client_id' => $client, 'order_ids' => '{'.$original.'}']);
        $this->assertDatabaseHas('clients', ['id' => $client, 'balance_cents' => 0]);
        $this->assertDatabaseCount('request_receipts', 1);
        $this->assertDatabaseCount('wallet_entries', 2);
        self::assertNotNull(DB::table('invoices')->where('id', $invoice)->value('paid_at'));
    }
}
