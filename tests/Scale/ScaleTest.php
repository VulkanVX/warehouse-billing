<?php

declare(strict_types=1);

namespace Tests\Scale;

use App\Billing\CandidateClients;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Opt-in, runs only against the dedicated test database. See README. */
final class ScaleTest extends TestCase
{
    public static function datasets(): iterable
    {
        yield 'funded' => [10000, 10, 100, 1000, '100000.00', 10000];
        yield 'short' => [10000, 10, 100, 900, '0.00', 0];
        yield 'large' => [1, 100000, 1, 100000, '1000.00', 1];
    }

    #[DataProvider('datasets')]
    public function test_billing_at_scale(int $clients, int $items, int $cost, int $opening, string $sum, int $paid): void
    {
        // Set-based fixture loading is outside the timings. Every opening credit is journalled.
        DB::unprepared(<<<SQL
            INSERT INTO clients (name, balance_cents)
            SELECT 'Fixture ' || n, $opening FROM generate_series(1, $clients) AS n;
            INSERT INTO wallet_entries (client_id, kind, delta_cents, balance_after_cents)
            SELECT id, 'opening', balance_cents, balance_cents FROM clients;
            INSERT INTO orders (client_id, amount_cents, status)
            SELECT id, $cost, 'arrived' FROM clients CROSS JOIN generate_series(1, $items);
            ANALYZE clients;
            ANALYZE invoices;
            ANALYZE orders;
            SQL);

        foreach (['issue', 'replay'] as $pass) {
            if ($pass === 'replay') {
                DB::unprepared('ANALYZE orders; ANALYZE invoices');
            }
            $this->explain("$clients-$opening-$pass");
            memory_reset_peak_usage();
            $start = hrtime(true);
            $status = Artisan::call('invoices:generate', ['--json' => true]);
            $elapsed = (hrtime(true) - $start) / 1e9;
            $result = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
            fprintf(STDERR, "%d x %d orders at %dc (%dc wallet), %s %.3fs, %.1f MiB peak, %s\n",
                $clients, $items, $cost, $opening, $pass, $elapsed,
                memory_get_peak_usage(true) / 1048576, json_encode($result));
            self::assertSame(0, $status);
            self::assertSame($pass === 'issue' ? $clients : 0, $result['issued']);
            self::assertSame($pass === 'issue' ? $sum : '0.00', $result['collected']);
            self::assertSame($pass === 'issue' ? $paid : 0, $result['paid']);
            self::assertSame($clients - $paid, $result['open']);
            $this->assertDatabaseCount('invoices', $clients);
            self::assertSame($clients * $items, DB::table('orders')->whereNotNull('invoice_id')->count());
            self::assertSame(($clients - $paid) * $opening, (int) DB::table('clients')->sum('balance_cents'));
        }

        if ($paid === 0) {
            $this->postJson('/clients/1/top-up', ['amount' => 1])->assertOk()
                ->assertJsonPath('balance', '0.00')->assertJsonCount(1, 'settled_invoice_ids');
        }
    }

    private function explain(string $name): void
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(CandidateClients::class)->scan()->current();
        DB::disableQueryLog();
        $statement = DB::getQueryLog()[0];
        $plan = DB::select('EXPLAIN (ANALYZE, BUFFERS) '.$statement['query'], $statement['bindings']);
        file_put_contents(storage_path("logs/plan-$name.txt"),
            implode("\n", array_column($plan, 'QUERY PLAN'))."\n");
    }
}
