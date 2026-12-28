<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Shared\ClientTransaction;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class ConcurrencyTest extends TestCase
{
    private function startProcess(int $id, string $op, string $amount, string $key): Process
    {
        $process = new Process(
            [PHP_BINARY, base_path('tests/process.php'), (string) $id, $op, $amount, $key],
            base_path(),
            ['APP_ENV' => 'testing', 'DB_DATABASE' => 'warehouse_test', 'LOG_CHANNEL' => 'null'],
            timeout: 20,
        );
        $process->start();

        return $process;
    }

    private function finish(Process $process): array
    {
        self::assertSame(0, $process->wait(), $process->getErrorOutput().$process->getOutput());

        return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function waitForLock(Process $competitor): void
    {
        // The large batch can commit thousands of other wallets before it
        // waits. Use the process deadline and observe the actual lock.
        do {
            $competitor->checkTimeout();
            $waiting = DB::scalar('SELECT EXISTS (
                SELECT FROM pg_locks WHERE NOT granted AND pg_backend_pid() = ANY(pg_blocking_pids(pid))
            )');
            if ($waiting) {
                break;
            }
            usleep(10000);
        } while ($competitor->isRunning());
        self::assertTrue($waiting, 'No competing database lock. '.$competitor->getErrorOutput());
    }

    public static function races(): iterable
    {
        // Initial cents, first operation, second operation, statuses, final cents, invoice count, payments.
        yield 'two charges' => [10000, ['charge', '80', 'a'], ['charge', '80', 'b'], 200, 409, 2000, 0, 0];
        yield 'two top-ups' => [0, ['top-up', '12', 'a'], ['top-up', '15', 'b'], 200, 200, 2700, 0, 0];
        yield 'debit first' => [1000, ['charge', '15', 'a'], ['top-up', '10', 'b'], 409, 200, 2000, 0, 0];
        yield 'credit first' => [1000, ['top-up', '10', 'b'], ['charge', '15', 'a'], 200, 200, 500, 0, 0];
        yield 'two billing runs' => [10000, ['bill', '', ''], ['bill', '', ''], 0, 0, 2000, 1, 1];
        yield 'charge before bill' => [10000, ['charge', '60', 'a'], ['bill', '', ''], 200, 0, 4000, 1, 0];
        yield 'bill before charge' => [10000, ['bill', '', ''], ['charge', '60', 'a'], 0, 409, 2000, 1, 1];
        yield 'bill before top-up' => [5000, ['bill', '', ''], ['top-up', '30', 'a'], 0, 200, 0, 1, 1];
        yield 'top-up before bill' => [5000, ['top-up', '30', 'a'], ['bill', '', ''], 200, 0, 0, 1, 1];
        yield 'replay' => [0, ['top-up', '15', 'x'], ['top-up', '15.00', 'x'], 200, 200, 1500, 0, 0];
        yield 'conflicting key' => [0, ['top-up', '15', 'x'], ['top-up', '17', 'x'], 200, 409, 1500, 0, 0];
        yield 'competing collectors' => [8000, ['top-up', '30', 'x'], ['bill', '', ''], 200, 0, 3000, 1, 1, true];
    }

    #[DataProvider('races')]
    public function test_overlapping_writes(
        int $initial, array $first, array $second, int $firstStatus, int $secondStatus,
        int $final, int $invoices, int $settled, bool $alreadyOpen = false,
    ): void {
        $id = $this->client($initial);
        if ($invoices) {
            $this->order($id, 5000);
            $this->order($id, 3000);
        }
        if ($alreadyOpen) {
            // Import an affordable unpaid invoice so both collectors have real work.
            app(ClientTransaction::class)->run($id, function () use ($id): void {
                $invoice = DB::table('invoices')->insertGetId(['client_id' => $id, 'total_cents' => 8000]);
                DB::table('orders')->where('client_id', $id)->update(['invoice_id' => $invoice]);
            });
        }

        // Hold the first lock until PostgreSQL confirms the second process is waiting.
        DB::beginTransaction();
        try {
            DB::table('clients')->where('id', $id)->lockForUpdate()->first();
            $competitor = $this->startProcess($id, ...$second);
            $this->waitForLock($competitor);

            [$op, $amount, $key] = $first;
            if ($op === 'bill') {
                self::assertSame($firstStatus, Artisan::call('invoices:generate', ['--json' => true]));
            } else {
                $this->postJson("/clients/$id/$op", ['amount' => $amount], ['Idempotency-Key' => $key])
                    ->assertStatus($firstStatus);
            }
            DB::commit();
        } finally {
            if (DB::transactionLevel()) {
                DB::rollBack();
            }
        }

        [$code, $body] = $this->finish($competitor);
        self::assertSame($secondStatus, $code, json_encode($body));
        $this->assertDatabaseHas('clients', ['id' => $id, 'balance_cents' => $final]);
        $this->assertDatabaseCount('invoices', $invoices);
        self::assertSame($settled, DB::table('wallet_entries')->whereNotNull('invoice_id')->count());
    }

    public function test_status_change_committed_before_billing_rechecks_eligibility(): void
    {
        $id = $this->client(1000);
        $order = $this->order($id, 100);
        $other = $this->client(100);
        $this->order($other, 100);
        DB::beginTransaction();
        try {
            DB::table('clients')->where('id', $id)->lockForUpdate()->first();
            DB::table('orders')->where('id', $order)->update(['status' => 'problem']);
            $competitor = $this->startProcess($id, 'bill', '', '');
            $this->waitForLock($competitor);
            $this->assertDatabaseHas('clients', ['id' => $other, 'balance_cents' => 0]);
            DB::commit();
        } finally {
            if (DB::transactionLevel()) {
                DB::rollBack();
            }
        }

        [$code, $summary] = $this->finish($competitor);
        self::assertSame(0, $code);
        self::assertSame(1, $summary['issued']);
        $this->assertDatabaseMissing('invoices', ['client_id' => $id]);
        $this->assertDatabaseHas('clients', ['id' => $id, 'balance_cents' => 1000]);
    }

    public function test_an_order_locked_without_its_client_never_causes_a_partial_invoice(): void
    {
        $this->fundedClientsWithOrders(501);
        $late = $this->order(1, 100);
        DB::beginTransaction();
        try {
            // Simulate an external writer that ignores the client-first rule.
            DB::table('orders')->where('id', $late)->update(['status' => 'problem']);
            [$exit, $summary] = $this->finish($this->startProcess(1, 'bill', '', ''));
            self::assertSame(1, $exit);
            self::assertSame(500, $summary['paid']);
            self::assertSame(1, $summary['failed']);
            $this->assertDatabaseMissing('invoices', ['client_id' => 1]);
            $this->assertDatabaseHas('clients', ['id' => 1, 'balance_cents' => 100]);
            $this->assertDatabaseHas('clients', ['id' => 501, 'balance_cents' => 0]);
            DB::commit();
        } finally {
            if (DB::transactionLevel()) {
                DB::rollBack();
            }
        }

        $this->artisan('invoices:generate')->assertSuccessful();
        $this->assertDatabaseHas('invoices', ['client_id' => 1, 'total_cents' => 100]);
        $this->assertDatabaseHas('orders', ['id' => $late, 'invoice_id' => null]);
    }

    public function test_many_locked_orders_postpone_only_their_own_clients(): void
    {
        $this->fundedClientsWithOrders(1001);
        DB::beginTransaction();
        try {
            // A bulk warehouse edit touches 20 clients spread over the first page.
            self::assertSame(20, DB::table('orders')->where('id', '<=', 500)->whereRaw('id % 25 = 3')->update(['status' => 'problem']));
            [$exit, $summary] = $this->finish($this->startProcess(1, 'bill', '', ''));
            self::assertSame(1, $exit);
            self::assertSame([981, 20], [$summary['paid'], $summary['failed']]);
        } finally {
            DB::rollBack();
        }
        self::assertSame(0, Artisan::call('invoices:generate', ['--json' => true]));
        self::assertSame('20.00', json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)['collected']);
    }

    public function test_a_locked_invoice_postpones_only_its_own_client(): void
    {
        $this->fundedClientsWithOrders(20);
        DB::table('orders')->where('client_id', 5)->update(['amount_cents' => 900]);
        self::assertSame(0, Artisan::call('invoices:generate'));
        DB::unprepared("INSERT INTO orders (client_id, amount_cents, status) SELECT id, 1, 'arrived' FROM clients");
        DB::beginTransaction();
        try {
            DB::table('invoices')->where('client_id', 5)->lockForUpdate()->first();
            [$exit, $summary] = $this->finish($this->startProcess(5, 'bill', '', ''));
            self::assertSame([1, 19, 1], [$exit, $summary['issued'], $summary['failed']]);
        } finally {
            DB::rollBack();
        }
        self::assertSame(0, Artisan::call('invoices:generate'));
        $this->assertDatabaseCount('invoices', 40);
    }

    public function test_an_uncommitted_new_order_blocks_neither_payments_nor_billing(): void
    {
        $id = $this->client(1000);
        $this->order($id, 300);
        DB::beginTransaction();
        try {
            $this->order($id, 200, 'ordered');
            self::assertSame(200, $this->finish($this->startProcess($id, 'top-up', '1', 'top'))[0]);
            self::assertSame(200, $this->finish($this->startProcess($id, 'charge', '2', 'pay'))[0]);
            self::assertSame(1, $this->finish($this->startProcess($id, 'bill', '', ''))[1]['paid']);
            DB::commit();
        } finally {
            if (DB::transactionLevel()) {
                DB::rollBack();
            }
        }
        $this->assertDatabaseHas('clients', ['id' => $id, 'balance_cents' => 600]);
    }

    public function test_top_up_waits_for_the_complete_invoice_import(): void
    {
        $id = $this->client();
        DB::beginTransaction();
        try {
            DB::table('clients')->where('id', $id)->lockForUpdate()->first();
            $invoice = DB::table('invoices')->insertGetId(['client_id' => $id, 'total_cents' => 3500]);
            $credit = $this->startProcess($id, 'top-up', '35', 'waiting-credit');
            $this->waitForLock($credit);
            DB::table('orders')->insert([
                'client_id' => $id, 'amount_cents' => 3500, 'status' => 'arrived', 'invoice_id' => $invoice,
            ]);
            DB::commit();
        } finally {
            if (DB::transactionLevel()) {
                DB::rollBack();
            }
        }

        [$status, $receipt] = $this->finish($credit);
        self::assertSame(200, $status);
        self::assertSame([$invoice], $receipt['settled_invoice_ids']);
        self::assertSame('0.00', $receipt['balance']);
    }

    public function test_reader_uses_committed_snapshot_and_another_wallet_remains_writable(): void
    {
        $id = $this->client(1000);
        $other = $this->client();
        $this->order($id, 800);

        DB::beginTransaction();
        try {
            $this->artisan('invoices:generate')->assertSuccessful();
            [$code, $view] = $this->finish($this->startProcess($id, 'read', '', 'reader'));
            self::assertSame(200, $code);
            self::assertSame('10.00', $view['balance']);
            self::assertSame([], $view['invoices']);
            self::assertSame(200, $this->finish($this->startProcess($other, 'top-up', '1', 'other'))[0]);
        } finally {
            DB::rollBack();
        }
        $this->assertDatabaseHas('clients', ['id' => $other, 'balance_cents' => 100]);
        $this->assertDatabaseCount('invoices', 0);
    }

    public static function busyPositions(): iterable
    {
        yield 'busy second' => [false];
        yield 'busy first' => [true];
    }

    #[DataProvider('busyPositions')]
    public function test_a_busy_wallet_does_not_hold_other_clients_in_the_same_batch(bool $busyFirst): void
    {
        $first = $this->client(100);
        $second = $this->client(100);
        [$busy, $ready] = $busyFirst ? [$first, $second] : [$second, $first];
        $this->order($ready, 100);
        $this->order($busy, 100);

        DB::beginTransaction();
        try {
            DB::table('clients')->where('id', $busy)->lockForUpdate()->first();
            $other = $this->startProcess($busy, 'bill', '', '');
            $this->waitForLock($other);
            // The available wallet must commit first, regardless of ID order.
            $this->assertDatabaseHas('clients', ['id' => $ready, 'balance_cents' => 0]);
            $this->assertDatabaseHas('clients', ['id' => $busy, 'balance_cents' => 100]);
        } finally {
            DB::rollBack();
        }
        [$exit, $summary] = $this->finish($other);
        self::assertSame(0, $exit);
        self::assertSame('2.00', $summary['collected']);
        $this->assertDatabaseCount('invoices', 2);
    }

    public function test_a_sustained_lock_on_client_one_does_not_block_the_fifth_page(): void
    {
        $this->fundedClientsWithOrders(2001);

        DB::beginTransaction();
        try {
            DB::table('clients')->where('id', 1)->lockForUpdate()->first();
            $billing = $this->startProcess(1, 'bill', '', '');
            $this->waitForLock($billing);
            $this->assertDatabaseHas('wallet_entries', ['client_id' => 2001, 'kind' => 'settlement']);
            [$exit, $summary] = $this->finish($billing);
        } finally {
            DB::rollBack();
        }

        self::assertSame(1, $exit);
        self::assertSame([
            'clients' => 2001, 'issued' => 2000, 'paid' => 2000, 'open' => 0,
            'failed' => 1, 'collected' => '2000.00',
        ], $summary);
        $this->assertDatabaseHas('clients', ['id' => 1, 'balance_cents' => 100]);
        $this->assertDatabaseHas('orders', ['client_id' => 1, 'invoice_id' => null]);

        foreach (['1.00', '0.00'] as $expected) {
            self::assertSame(0, Artisan::call('invoices:generate', ['--json' => true]));
            self::assertSame($expected, json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)['collected']);
        }
        self::assertSame(2001, DB::table('wallet_entries')->where('kind', 'settlement')->count());
    }

    public function test_a_small_credit_does_not_wait_on_later_invoices_it_cannot_reach(): void
    {
        $id = $this->client();
        DB::unprepared(<<<SQL
            INSERT INTO invoices (client_id, total_cents, issued_at)
            SELECT $id, CASE WHEN n = 1 THEN 100 ELSE 1 END, '2026-03-01 10:00:00+00'
            FROM generate_series(1, 1000) n;
            INSERT INTO orders (client_id, amount_cents, status, invoice_id)
            SELECT client_id, total_cents, 'arrived', id FROM invoices;
            SQL);

        DB::beginTransaction();
        try {
            DB::table('invoices')->where('id', 1000)->lockForUpdate()->first();
            [$code, $body] = $this->finish($this->startProcess($id, 'top-up', '0.01', 'small'));
            self::assertSame(200, $code);
            self::assertSame('0.01', $body['balance']);
            self::assertSame([], $body['settled_invoice_ids']);
            self::assertSame(1000, DB::table('invoices')->whereNull('paid_at')->count());

            // The €1 now available pays exactly the oldest invoice.
            [$code, $body] = $this->finish($this->startProcess($id, 'top-up', '0.99', 'rest'));
            self::assertSame(200, $code);
            self::assertSame('0.00', $body['balance']);
            self::assertSame([1], $body['settled_invoice_ids']);
        } finally {
            DB::rollBack();
        }
        self::assertSame(999, DB::table('invoices')->whereNull('paid_at')->count());
    }

    public function test_replay_can_skip_a_short_wallet_while_its_top_up_is_uncommitted(): void
    {
        $id = $this->client(5000);
        $this->order($id, 8000);
        $this->artisan('invoices:generate')->assertSuccessful();

        DB::beginTransaction();
        try {
            $this->postJson("/clients/$id/top-up", ['amount' => 30])
                ->assertOk()->assertJsonCount(1, 'settled_invoice_ids');
            // The other connection sees the old balance. It must not wait on our lock.
            [$code, $summary] = $this->finish($this->startProcess($id, 'bill', '', ''));
            self::assertSame(0, $code);
            self::assertSame(1, $summary['open']);
            self::assertSame('0.00', $summary['collected']);
            DB::commit();
        } finally {
            if (DB::transactionLevel()) {
                DB::rollBack();
            }
        }

        $this->assertDatabaseHas('clients', ['id' => $id, 'balance_cents' => 0]);
        self::assertSame(1, DB::table('wallet_entries')->where('kind', 'settlement')->count());
        self::assertSame(0, DB::table('invoices')->whereNull('paid_at')->count());
    }
}
