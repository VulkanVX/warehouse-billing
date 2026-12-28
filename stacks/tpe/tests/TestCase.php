<?php

declare(strict_types=1);

namespace Tests;

use App\Shared\ClientTransaction;
use App\Wallet\Wallet;
use App\Wallet\WalletWriter;
use Illuminate\Foundation\Testing\TestCase as LaravelTestCase;
use Illuminate\Support\Facades\DB;
use RuntimeException;

abstract class TestCase extends LaravelTestCase
{
    private static bool $migrated = false;

    protected function setUp(): void
    {
        parent::setUp();

        if (! app()->environment('testing') || DB::scalar('SELECT current_database()') !== 'warehouse_test') {
            throw new RuntimeException('Run tests only on warehouse_test.');
        }

        if (! self::$migrated) {
            $this->artisan('migrate', ['--force' => true])->assertSuccessful();
            require_once base_path('docker/verify-layout.php');
            verifyLeanLayout(DB::connection()->getPdo());
            self::$migrated = true;
        }

        // Commit fixtures so independent PostgreSQL sessions can see them.
        DB::statement('TRUNCATE clients, invoices, invoice_lines, orders, wallet_entries, request_receipts, billing_runs, seed_markers RESTART IDENTITY');
    }

    protected function tearDown(): void
    {
        try {
            if ($this->app && self::$migrated) {
                self::assertSame([], DB::select(file_get_contents(database_path('reconcile.sql'))));
            }
        } finally {
            parent::tearDown();
        }
    }

    protected function client(int $balanceCents = 0): int
    {
        $id = DB::table('clients')->insertGetId(['name' => 'Test account']);
        if ($balanceCents > 0) {
            app(ClientTransaction::class)->run($id,
                fn (Wallet $wallet) => app(WalletWriter::class)->open($wallet, $balanceCents));
        }

        return $id;
    }

    protected function order(int $clientId, int $cents, string $status = 'arrived'): int
    {
        return DB::table('orders')->insertGetId([
            'client_id' => $clientId, 'amount_cents' => $cents, 'status' => $status,
        ]);
    }

    protected function fundedClientsWithOrders(int $count): void
    {
        DB::unprepared(<<<SQL
            INSERT INTO clients (name, balance_cents)
            SELECT 'Test ' || n, 100 FROM generate_series(1, $count) n;
            INSERT INTO wallet_entries (client_id, kind, delta_cents, balance_after_cents)
            SELECT id, 'opening', 100, 100 FROM clients;
            INSERT INTO orders (client_id, amount_cents, status)
            SELECT id, 100, 'arrived' FROM clients;
            SQL);
    }
}
