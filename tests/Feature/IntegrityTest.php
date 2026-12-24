<?php

declare(strict_types=1);

namespace Tests\Feature;

use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class IntegrityTest extends TestCase
{
    /** Install a real database failure at one write boundary. Always remove the trigger. */
    private function inject(string $event, string $condition, Closure $exercise, string $state = 'P0001'): void
    {
        DB::unprepared(<<<SQL
            CREATE FUNCTION test_billing_fault() RETURNS trigger LANGUAGE plpgsql AS
            'BEGIN RAISE EXCEPTION ''injected billing error'' USING ERRCODE = ''{$state}''; END;';
            CREATE TRIGGER test_billing_fault {$event} FOR EACH ROW WHEN ({$condition})
            EXECUTE FUNCTION test_billing_fault();
            SQL);
        try {
            $exercise();
        } finally {
            DB::unprepared('DROP FUNCTION test_billing_fault() CASCADE');
        }
    }

    public static function failurePoints(): iterable
    {
        yield 'after invoice creation' => ['BEFORE UPDATE ON orders'];
        yield 'after order linking' => ['BEFORE UPDATE ON clients'];
        yield 'after updating balance' => ['BEFORE INSERT ON wallet_entries'];
        yield 'after inserting debit' => ['BEFORE UPDATE ON invoices'];
    }

    #[DataProvider('failurePoints')]
    public function test_a_failed_client_rolls_back_while_other_clients_finish(string $event): void
    {
        $a = $this->client(500);
        $b = $this->client(500);
        $c = $this->client(500);
        foreach ([$a, $b, $c] as $client) {
            $this->order($client, 200);
        }
        $column = str_ends_with($event, 'clients') ? 'id' : 'client_id';
        $this->inject($event, "NEW.$column = $b", function (): void {
            $this->artisan('invoices:generate')->assertFailed();
        });
        $this->assertDatabaseCount('invoices', 2);
        $this->assertDatabaseHas('clients', ['id' => $b, 'balance_cents' => 500]);
        $this->assertDatabaseHas('orders', ['client_id' => $b, 'invoice_id' => null]);
        $this->assertDatabaseCount('wallet_entries', 5);
        $this->artisan('invoices:generate')->assertSuccessful();
        $this->assertDatabaseCount('invoices', 3);
        $this->assertDatabaseCount('wallet_entries', 6);
    }

    public function test_failed_second_settlement_rolls_back_the_credit_first_payment_and_receipt(): void
    {
        $id = $this->client();
        foreach ([100, 200, 300] as $amount) {
            $this->order($id, $amount);
            $this->artisan('invoices:generate')->assertSuccessful();
        }
        $url = "/clients/$id/top-up";
        $key = ['Idempotency-Key' => 'retry-after-rollback'];
        $this->inject('BEFORE INSERT ON wallet_entries', 'NEW.delta_cents = -200', function () use ($url, $key): void {
            $this->postJson($url, ['amount' => 6], $key)->assertStatus(500)->assertDontSee('injected billing error');
        });
        $this->assertDatabaseCount('wallet_entries', 0);
        $this->assertDatabaseCount('request_receipts', 0);
        self::assertSame(3, DB::table('invoices')->whereNull('paid_at')->count());
        $this->assertDatabaseHas('clients', ['id' => $id, 'balance_cents' => 0]);
        $this->postJson($url, ['amount' => 6], $key)->assertOk()
            ->assertJsonPath('balance', '0.00')->assertJsonCount(3, 'settled_invoice_ids');
        $this->assertDatabaseCount('wallet_entries', 4);
    }

    public static function transientErrors(): iterable
    {
        yield 'serialization retry' => ['40001', 2, 200];
        yield 'deadlock retry' => ['40P01', 1, 200];
        yield 'attempts exhausted' => ['40P01', 4, 503];
        yield 'unknown outcome is never retried automatically' => ['40003', 1, 503];
        yield 'lock timeout' => ['55P03', 1, 503];
    }

    #[DataProvider('transientErrors')]
    public function test_retry_policy_respects_abort_type_and_attempt_budget(string $state, int $failures, int $status): void
    {
        $id = $this->client();
        // Sequence increments survive rollback, letting the trigger fail exactly N attempts.
        DB::statement('CREATE TEMP SEQUENCE retry_probe');
        try {
            $when = "nextval('retry_probe') <= $failures";
            $this->inject('BEFORE INSERT ON wallet_entries', $when, function () use ($id, $status): void {
                $this->postJson("/clients/$id/top-up", ['amount' => 1], ['Idempotency-Key' => 'retry'])
                    ->assertStatus($status);
            }, $state);
            $attempts = in_array($state, ['40001', '40P01'], true) ? min(3, $failures + 1) : 1;
            self::assertSame($attempts, DB::scalar('SELECT last_value FROM retry_probe'));
            $this->assertDatabaseCount('wallet_entries', $status === 200 ? 1 : 0);
            $this->assertDatabaseCount('request_receipts', $status === 200 ? 1 : 0);
        } finally {
            DB::statement('DROP SEQUENCE retry_probe');
        }
    }

    public static function dropMoments(): iterable
    {
        yield 'while saving' => ['TRIGGER', ''];
        yield 'while committing' => ['CONSTRAINT TRIGGER', 'DEFERRABLE INITIALLY DEFERRED'];
    }

    #[DataProvider('dropMoments')]
    public function test_a_connection_lost_during_a_payment_returns_503_and_the_retry_pays_once(string $kind, string $timing): void
    {
        $id = $this->client(500);
        DB::unprepared(<<<SQL
            CREATE FUNCTION drop_connection() RETURNS trigger LANGUAGE plpgsql AS
            'BEGIN PERFORM pg_terminate_backend(pg_backend_pid()); PERFORM pg_sleep(1); RETURN NULL; END;';
            CREATE $kind drop_connection AFTER INSERT ON wallet_entries $timing
                FOR EACH ROW EXECUTE FUNCTION drop_connection();
            SQL);
        $charge = fn () => $this->postJson("/clients/$id/charge", ['amount' => 1], ['Idempotency-Key' => 'dropped']);
        try {
            $charge()->assertStatus(503)->assertJsonPath('code', 'service_unavailable');
        } finally {
            DB::unprepared('DROP FUNCTION drop_connection() CASCADE');
        }
        $this->assertDatabaseHas('clients', ['id' => $id, 'balance_cents' => 500]);
        $this->assertDatabaseCount('request_receipts', 0);
        $charge()->assertOk()->assertJsonPath('balance', '4.00');
        $charge()->assertOk()->assertJsonPath('balance', '4.00');
        $this->assertDatabaseCount('wallet_entries', 2);
    }

    public function test_database_failure_logs_only_safe_diagnostics_for_the_returned_request_id(): void
    {
        $id = $this->client(500);
        Log::spy();
        $this->inject('BEFORE INSERT ON wallet_entries', 'NEW.delta_cents < 0', function () use ($id): void {
            $response = $this->postJson("/clients/$id/charge", ['amount' => 1], ['Idempotency-Key' => 'private-key'])
                ->assertStatus(503)->assertDontSee('55P03')->assertDontSee('injected billing error');
            $requestId = $response->json('request_id');
            self::assertNotEmpty($requestId);
            $response->assertHeader('X-Request-ID', $requestId);
            Log::shouldHaveReceived('error')->with('Warehouse request failed', [
                'request_id' => $requestId,
                'operation' => 'charge',
                'status' => 503,
                'exception_class' => QueryException::class,
                'sqlstate' => '55P03',
            ])->once();
        }, '55P03');
    }

    public function test_out_of_range_aggregate_cannot_create_a_partial_invoice(): void
    {
        $id = $this->client();
        $this->order($id, PHP_INT_MAX);
        $this->order($id, 1);
        $this->artisan('invoices:generate')->assertFailed();
        $this->assertDatabaseCount('invoices', 0);
        self::assertSame(2, DB::table('orders')->whereNull('invoice_id')->count());
    }

    public function test_database_guards_reject_invalid_ownership_double_payment_and_history_edits(): void
    {
        $id = $this->client(500);
        $this->order($id, 200);
        $this->artisan('invoices:generate')->assertSuccessful();
        $other = $this->order($this->client(), 200);
        $number = DB::table('invoices')->value('id');
        $statements = [
            "UPDATE clients SET balance_cents = -1 WHERE id = $id",
            "INSERT INTO orders (client_id, amount_cents, status) VALUES ($id, 0, 'arrived')",
            "INSERT INTO orders (client_id, amount_cents, status) VALUES ($id, 10, 'unknown')",
            "UPDATE orders SET invoice_id = $number WHERE id = $other",
            "UPDATE orders SET amount_cents = 99 WHERE client_id = $id",
            "UPDATE orders SET invoice_id = NULL WHERE client_id = $id",
            "DELETE FROM orders WHERE client_id = $id",
            'UPDATE invoices SET total_cents = 1',
            'UPDATE invoices SET paid_at = NULL',
            'DELETE FROM wallet_entries',
            'UPDATE wallet_entries SET balance_after_cents = 0',
            'INSERT INTO wallet_entries (client_id, kind, delta_cents, invoice_id, balance_after_cents)
             SELECT client_id, kind, delta_cents, invoice_id, balance_after_cents
             FROM wallet_entries WHERE invoice_id IS NOT NULL',
        ];
        foreach ($statements as $statement) {
            DB::beginTransaction();
            try {
                DB::statement($statement);
                self::fail("Database accepted $statement");
            } catch (QueryException $error) {
                // Constraint violations (23) or explicit trigger errors (P0), never SQL syntax errors.
                self::assertContains(substr((string) $error->getCode(), 0, 2), ['23', 'P0'], $statement);
            } finally {
                DB::rollBack();
            }
        }
    }
}
