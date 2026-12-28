<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use TypeError;

final class BillingFailureTest extends TestCase
{
    private function assertInterrupted(): void
    {
        self::assertSame(1, Artisan::call('invoices:generate', ['--json' => true]));
        self::assertSame(['complete' => false, 'code' => 'billing_interrupted'],
            json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR));
    }

    public static function systemicFaults(): iterable
    {
        yield 'programming error' => ['type'];
        yield 'connection exception' => ['08006'];
        yield 'unknown statement outcome' => ['40003'];
        yield 'missing table' => ['42P01'];
    }

    #[DataProvider('systemicFaults')]
    public function test_a_systemic_error_stops_after_one_attempt(string $fault): void
    {
        $this->fundedClientsWithOrders(500);
        $attempts = 0;
        DB::listen(function ($query) use ($fault, &$attempts) {
            if (str_contains($query->sql, 'WITH picked AS')) {
                $attempts++;
                if ($fault === 'type') {
                    throw new TypeError('Internal error that must not reach the output');
                }
                $exception = new PDOException('Private database error');
                $exception->errorInfo = [$fault];
                throw $exception;
            }
        });

        $this->assertInterrupted();
        self::assertSame(1, $attempts);
        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseCount('wallet_entries', 500);
    }

    public static function clientFaults(): iterable
    {
        yield 'overflow' => ['22003'];
        yield 'duplicate record' => ['23505'];
        yield 'deadlock' => ['40P01'];
        yield 'row lock' => ['55P03'];
        yield 'timeout' => ['57014'];
        yield 'unreadable block' => ['58030'];
        yield 'trigger rejection' => ['P0001'];
        yield 'corrupted row' => ['XX001'];
    }

    #[DataProvider('clientFaults')]
    public function test_many_damaged_clients_never_stop_the_others(string $state): void
    {
        $this->fundedClientsWithOrders(600);
        DB::unprepared(<<<SQL
            CREATE FUNCTION damaged_client() RETURNS trigger LANGUAGE plpgsql AS
            'BEGIN RAISE EXCEPTION ''Private detail'' USING ERRCODE = ''$state''; END;';
            CREATE TRIGGER damaged_client BEFORE INSERT ON invoices FOR EACH ROW
                WHEN (NEW.client_id % 50 = 7) EXECUTE FUNCTION damaged_client();
            SQL);
        try {
            self::assertSame(1, Artisan::call('invoices:generate', ['--json' => true]));
            self::assertSame([
                'clients' => 600, 'issued' => 588, 'paid' => 588, 'open' => 0, 'failed' => 12, 'collected' => '588.00',
            ], json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR));
        } finally {
            DB::unprepared('DROP FUNCTION damaged_client() CASCADE');
        }
        self::assertSame(0, Artisan::call('invoices:generate', ['--json' => true]));
        self::assertSame('12.00', json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)['collected']);
    }

    public function test_a_fault_in_every_client_still_ends_with_a_full_report(): void
    {
        $this->fundedClientsWithOrders(501);
        DB::unprepared(<<<'SQL'
            CREATE SEQUENCE rejected_attempts;
            CREATE FUNCTION refuse_invoices() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                PERFORM nextval('rejected_attempts');
                RAISE EXCEPTION 'Test rejection' USING ERRCODE = '23514';
            END $$;
            CREATE TRIGGER refuse_invoices BEFORE INSERT ON invoices FOR EACH STATEMENT
                EXECUTE FUNCTION refuse_invoices();
            SQL);
        try {
            self::assertSame(1, Artisan::call('invoices:generate', ['--json' => true]));
            self::assertSame(501, json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)['failed']);
            // One attempt for the page, one for each of its clients, one for the last page.
            self::assertSame(502, DB::scalar('SELECT last_value FROM rejected_attempts'));
            $this->assertDatabaseCount('invoices', 0);
        } finally {
            DB::unprepared('DROP FUNCTION refuse_invoices() CASCADE; DROP SEQUENCE rejected_attempts');
        }
    }

    public function test_an_invoice_with_a_stray_payment_row_blocks_only_its_own_client(): void
    {
        $this->fundedClientsWithOrders(3);
        DB::table('orders')->where('client_id', 1)->update(['amount_cents' => 500]);
        self::assertSame(0, Artisan::call('invoices:generate'));
        // Damage that the constraints allow: a payment by hand, without closing the invoice.
        DB::unprepared("INSERT INTO wallet_entries (client_id, kind, delta_cents, balance_after_cents, invoice_id)
                SELECT 1, 'settlement', -500, 0, id FROM invoices WHERE client_id = 1;
            UPDATE clients SET balance_cents = 900;
            INSERT INTO orders (client_id, amount_cents, status) SELECT id, 100, 'arrived' FROM clients");
        try {
            self::assertSame(1, Artisan::call('invoices:generate', ['--json' => true]));
            $summary = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame([2, 1], [$summary['paid'], $summary['failed']]);
            $this->artisan('billing:reconcile')->assertFailed();
        } finally {
            DB::statement('TRUNCATE clients, invoices, invoice_lines, orders, wallet_entries, request_receipts');
        }
    }

    public function test_a_failure_after_the_first_page_withholds_totals_and_retry_finishes_once(): void
    {
        $this->fundedClientsWithOrders(2001);
        DB::unprepared(<<<'SQL'
            CREATE FUNCTION interrupt_billing() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'Injected database error' USING ERRCODE = '42P01';
            END $$;
            CREATE TRIGGER interrupt_billing BEFORE INSERT ON invoices FOR EACH ROW
                WHEN (NEW.client_id = 501) EXECUTE FUNCTION interrupt_billing();
            SQL);
        try {
            $this->assertInterrupted();
        } finally {
            DB::unprepared('DROP FUNCTION interrupt_billing() CASCADE');
        }
        self::assertSame(500, DB::table('wallet_entries')->where('kind', 'settlement')->count());
        self::assertSame(0, Artisan::call('invoices:generate', ['--json' => true]));
        $summary = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(1501, $summary['paid']);
        self::assertSame(2001, DB::table('wallet_entries')->where('kind', 'settlement')->count());
        $this->artisan('billing:reconcile')->assertSuccessful();
    }
}
