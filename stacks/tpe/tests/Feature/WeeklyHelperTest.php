<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Billing\WeeklyRun;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClassConstant;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class WeeklyHelperTest extends TestCase
{
    private function helper(int $parent, int $lock, string $input, bool $kernel = false): Process
    {
        // Inspect the actual container after EOF without changing the JSON reply channel.
        $code = 'require "docker/weekly-worker.php"; fwrite(STDERR, get_class(app()));';
        $worker = new Process([PHP_BINARY, '-r', $code, '--', (string) $parent, (string) $lock], base_path(), [
            'APP_ENV' => 'testing', 'DB_DATABASE' => 'warehouse_test', 'LOG_CHANNEL' => 'null',
            'DB_HOST' => config('database.connections.pgsql.host'),
            'TPE_WEEKLY' => '1', 'TPE_GUARD_KEYS' => '1',
            // A nonempty cache path selects normal bootstrap even before a cache is built.
            'APP_CONFIG_CACHE' => $kernel ? storage_path('framework/weekly-test-config.php') : false,
        ], $input, 20);
        $worker->run();

        return $worker;
    }

    public static function bootstraps(): iterable
    {
        yield 'environment' => [false];
        yield 'kernel fallback' => [true];
    }

    #[DataProvider('bootstraps')]
    public function test_worker_replays_groups_without_duplicate_invoices_or_debits(bool $kernel): void
    {
        $paid = $this->client(500);
        $open = $this->client(100);
        $this->order($paid, 199);
        $this->order($open, 200);
        $post = fn () => $this->postJson("/clients/$paid/top-up", ['amount' => '0.01'], ['Idempotency-Key' => 'helper']);
        $receipt = $post()->assertOk()->assertJsonPath('balance', '5.01')->getContent();

        $lock = (new ReflectionClassConstant(WeeklyRun::class, 'LOCK'))->getValue();
        $parent = DB::scalar('SELECT pg_backend_pid()');
        $line = json_encode([$paid, $open], JSON_THROW_ON_ERROR)."\n";
        self::assertTrue(DB::scalar('SELECT pg_try_advisory_lock_shared(?)', [$lock]));
        try {
            $worker = $this->helper($parent, $lock, $line.$line, $kernel);
        } finally {
            self::assertTrue(DB::scalar('SELECT pg_advisory_unlock_shared(?)', [$lock]));
        }

        self::assertSame(0, $worker->getExitCode(), $worker->getErrorOutput());
        // Docker excludes local env files. A developer checkout with a file must fall back.
        $files = is_file(base_path('.env')) || is_file(base_path('.env.testing'))
            || is_file(base_path('bootstrap/cache/config.php'));
        self::assertSame($kernel || $files ? Application::class : Container::class, $worker->getErrorOutput());
        $reply = array_map(static fn ($row) => json_decode($row, true, flags: JSON_THROW_ON_ERROR),
            explode("\n", rtrim($worker->getOutput(), "\n")));
        self::assertSame([
            ['ids' => [$paid, $open], 'issued' => 2, 'paid' => 1, 'open' => 1, 'collected' => '1.99', 'errors' => [], 'busy' => []],
            ['ids' => [$paid, $open], 'issued' => 0, 'paid' => 0, 'open' => 1, 'collected' => '0.00', 'errors' => [], 'busy' => []],
        ], $reply);
        self::assertSame($receipt, $post()->assertOk()->getContent());
        $this->assertDatabaseCount('request_receipts', 1);
        $this->assertDatabaseCount('invoices', 2);
        $this->assertDatabaseCount('billing_runs', 0);
        $this->assertDatabaseCount('wallet_entries', 4);
        $this->assertDatabaseHas('wallet_entries', ['client_id' => $paid, 'kind' => 'settlement', 'delta_cents' => -199]);
        $this->assertDatabaseHas('clients', ['id' => $paid, 'balance_cents' => 302]);
        $this->assertDatabaseHas('clients', ['id' => $open, 'balance_cents' => 100]);
    }

    public function test_worker_rejects_wrong_coordinator_and_invalid_groups_without_writing(): void
    {
        $this->fundedClientsWithOrders(1);
        $lock = (new ReflectionClassConstant(WeeklyRun::class, 'LOCK'))->getValue();
        $parent = DB::scalar('SELECT pg_backend_pid()');
        self::assertTrue(DB::scalar('SELECT pg_try_advisory_lock_shared(?)', [$lock]));
        try {
            $cases = [
                [0, '[1]'],
                [$parent, '[1,"2"]'],
                [$parent, '{'],
                [$parent, json_encode(range(1, WeeklyRun::WALLETS_PER_TRANSACTION + 1), JSON_THROW_ON_ERROR)],
            ];
            foreach ($cases as [$pid, $group]) {
                $worker = $this->helper($pid, $lock, $group."\n");
                self::assertSame(1, $worker->getExitCode());
                self::assertSame('', $worker->getOutput());
                self::assertSame("Weekly helper stopped. Check the pending run and reconcile.\n", $worker->getErrorOutput());
            }
        } finally {
            self::assertTrue(DB::scalar('SELECT pg_advisory_unlock_shared(?)', [$lock]));
        }

        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseCount('wallet_entries', 1);
        $this->assertDatabaseCount('billing_runs', 0);
        $this->assertDatabaseHas('orders', ['client_id' => 1, 'invoice_id' => null]);
    }
}
