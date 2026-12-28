<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Billing\CandidateClients;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class ArrivalHintTest extends TestCase
{
    private function candidates(): array
    {
        $ids = [];
        foreach (app(CandidateClients::class)->scan() as $page) {
            array_push($ids, ...array_keys($page));
        }

        return $ids;
    }

    private function bill(int $exit = 0): array
    {
        self::assertSame($exit, Artisan::call('invoices:generate', ['--json' => true]));

        return json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    }

    public static function arrivals(): iterable
    {
        yield 'arrives before billing and commits afterwards' => [false, false];
        yield 'arrives and commits after the picking snapshot' => [true, false];
        yield 'older order arrives before selection and commits afterwards' => [false, true];
        yield 'older order arrives after the picking snapshot' => [true, true];
    }

    #[DataProvider('arrivals')]
    public function test_a_concurrent_arrival_survives_consumption_of_the_old_hint(bool $during, bool $existing): void
    {
        $id = $this->client(1000);
        $late = $existing ? $this->order($id, 200, 'ordered') : null;
        $first = $this->order($id, 300);
        // The invoice INSERT occurs after the order selection. Hold it until
        // the second transaction records an arrival and releases the gate.
        if ($during) {
            DB::unprepared(<<<'SQL'
                CREATE FUNCTION gate_invoice_insert() RETURNS trigger LANGUAGE plpgsql AS $$
                BEGIN
                    PERFORM pg_advisory_xact_lock(873091);
                    RETURN NEW;
                END $$;
                CREATE TRIGGER gate_invoice BEFORE INSERT ON invoices
                    FOR EACH ROW EXECUTE FUNCTION gate_invoice_insert();
                SQL);
        }
        $worker = new Process(
            [PHP_BINARY, base_path('tests/process.php'), (string) $id, 'bill', '', ''],
            base_path(),
            ['APP_ENV' => 'testing', 'DB_DATABASE' => 'warehouse_test', 'LOG_CHANNEL' => 'null'],
            timeout: 20,
        );
        DB::beginTransaction();
        try {
            if ($during) {
                DB::select('SELECT pg_advisory_xact_lock(873091)');
                $worker->start();
                do {
                    $worker->checkTimeout();
                    $waiting = DB::scalar("SELECT EXISTS (
                        SELECT FROM pg_locks WHERE locktype='advisory' AND objid=873091
                        AND NOT granted AND pg_backend_pid() = ANY(pg_blocking_pids(pid)))");
                    if ($waiting) {
                        break;
                    }
                    usleep(5000);
                } while ($worker->isRunning());
                self::assertTrue($waiting, 'Billing never reached the invoice gate.');
            }
            if ($existing) {
                self::assertSame(1, DB::table('orders')->where('id', $late)->update(['status' => 'arrived']));
            } else {
                $late = $this->order($id, 200);
            }
            if ($during) {
                DB::commit();
            } else {
                $worker->start();
            }
            self::assertSame(0, $worker->wait(), $worker->getErrorOutput());
            [$code, $summary] = json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame([0, 1, 1, '3.00'], [$code, $summary['issued'], $summary['paid'], $summary['collected']]);
            if (! $during) {
                DB::commit();
            }
        } finally {
            if (DB::transactionLevel()) {
                DB::rollBack();
            }
            if ($worker->isRunning()) {
                $worker->stop();
            }
            if ($during) {
                DB::unprepared('DROP FUNCTION gate_invoice_insert() CASCADE');
            }
        }

        $this->assertDatabaseHas('clients', ['id' => $id, 'balance_cents' => 700]);
        $this->assertDatabaseHas('orders', ['id' => $late, 'invoice_id' => null]);
        $this->assertDatabaseHas('arrival_hints', ['client_id' => $id]);
        self::assertSame([$id], $this->candidates());
        $this->getJson("/clients/$id")->assertOk()->assertJsonPath('invoices.0.order_ids', [$first]);

        $next = $this->bill();
        self::assertSame([1, 1, '2.00'], [$next['issued'], $next['paid'], $next['collected']]);
        $this->getJson("/clients/$id")->assertOk()->assertJsonPath('balance', '5.00')
            ->assertJsonPath('invoices.0.order_ids', [$late])->assertJsonPath('invoices.1.order_ids', [$first]);
        $this->assertDatabaseCount('invoice_lines', 2);
        $this->assertDatabaseMissing('arrival_hints', ['client_id' => $id]);
        self::assertSame(0, $this->bill()['clients']);
    }

    public function test_stale_and_duplicate_hints_never_decide_order_eligibility(): void
    {
        $old = $this->client(1000);
        $owner = $this->client(1000);
        $cancelled = $this->order($old, 200);
        $moved = $this->order($old, 300);
        $gone = $this->order($old, 50);
        $pending = $this->order($owner, 100, 'ordered');
        DB::table('orders')->where('id', $cancelled)->update(['status' => 'problem']);
        DB::table('orders')->where('id', $gone)->delete();
        DB::table('orders')->where('id', $moved)->update(['client_id' => $owner]);
        DB::table('orders')->where('id', $pending)->update(['status' => 'arrived']);
        DB::table('orders')->where('id', $pending)->update(['amount_cents' => 150]);
        self::assertSame([$owner], $this->candidates());
        $run = $this->bill();
        self::assertSame([1, 1, 1, '4.50'], [$run['clients'], $run['issued'], $run['paid'], $run['collected']]);
        $this->assertDatabaseHas('clients', ['id' => $old, 'balance_cents' => 1000]);
        $this->getJson("/clients/$owner")->assertOk()->assertJsonPath('balance', '5.50')
            ->assertJsonPath('invoices.0.order_ids', [$moved, $pending]);
        self::assertSame([], $this->candidates());
        DB::table('orders')->where('id', $cancelled)->update(['status' => 'arrived']);
        self::assertSame([$old], $this->candidates());
        self::assertSame('2.00', $this->bill()['collected']);
        $this->assertDatabaseHas('clients', ['id' => $old, 'balance_cents' => 800]);
        self::assertSame(0, $this->bill()['issued']);
    }

    public function test_failed_settlement_restores_the_hint_and_rolls_back_projected_lines(): void
    {
        $id = $this->client(1000);
        $lines = [$this->order($id, 200), $this->order($id, 300)];
        DB::unprepared(<<<'SQL'
            CREATE FUNCTION refuse_after_link() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'Injected settlement failure' USING ERRCODE = '23514';
            END $$;
            CREATE TRIGGER refuse_payment BEFORE INSERT ON wallet_entries
                FOR EACH ROW WHEN (NEW.kind='settlement') EXECUTE FUNCTION refuse_after_link();
            SQL);
        try {
            self::assertSame(1, $this->bill(1)['failed']);
        } finally {
            DB::unprepared('DROP FUNCTION refuse_after_link() CASCADE');
        }
        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseCount('invoice_lines', 0);
        $this->assertDatabaseCount('wallet_entries', 1);
        $this->assertDatabaseHas('clients', ['id' => $id, 'balance_cents' => 1000]);
        self::assertSame([$id], $this->candidates());
        self::assertSame('5.00', $this->bill()['collected']);
        $this->getJson("/clients/$id")->assertOk()->assertJsonPath('balance', '5.00')
            ->assertJsonPath('invoices.0.order_ids', $lines);
        self::assertSame(0, $this->bill()['issued']);
    }
}
