<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Billing\WeeklyRun;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class WeeklyRunTest extends TestCase
{
    private const string MONDAY = '2026-03-30 05:00:00 UTC';

    /** @return ?array The summary, or null when the command had nothing to do. */
    private function runIfDue(int $exit = 0): ?array
    {
        self::assertSame($exit, Artisan::call('invoices:generate', ['--if-due' => true, '--json' => true]));

        return json_decode(Artisan::output() ?: 'null', true, flags: JSON_THROW_ON_ERROR);
    }

    private function refuse(string $state): void
    {
        DB::unprepared(<<<SQL
            CREATE FUNCTION refuse_client() RETURNS trigger LANGUAGE plpgsql AS
            'BEGIN RAISE EXCEPTION ''refused'' USING ERRCODE = ''$state''; END;';
            CREATE TRIGGER refuse_client BEFORE INSERT ON invoices FOR EACH ROW
                WHEN (NEW.client_id = 2) EXECUTE FUNCTION refuse_client();
            SQL);
    }

    public static function moments(): iterable
    {
        yield 'a second early' => ['2026-03-30 04:59:59 UTC', '2026-03-23 06:00:00'];
        yield 'on time in summer' => [self::MONDAY, '2026-03-30 05:00:00'];
        yield 'a second early after clocks go back' => ['2026-10-26 05:59:59 UTC', '2026-10-19 05:00:00'];
        yield 'on time in winter' => ['2026-10-26 06:00:00 UTC', '2026-10-26 06:00:00'];
        yield 'Sunday night' => ['2026-04-05 20:59:59 UTC', '2026-03-30 05:00:00'];
        yield 'new year' => ['2027-01-01 00:00:00 UTC', '2026-12-28 06:00:00'];
    }

    #[DataProvider('moments')]
    public function test_due_time_is_the_latest_monday_morning_in_vilnius(string $now, string $due): void
    {
        $this->travelTo(now()->parse($now));
        self::assertSame($due, WeeklyRun::dueAt()->format('Y-m-d H:i:s'));
    }

    public function test_the_scheduler_keeps_asking_so_no_single_minute_matters(): void
    {
        $events = array_filter(app(Schedule::class)->events(),
            static fn ($event) => str_contains($event->command ?? '', 'invoices:generate --if-due'));
        self::assertCount(1, $events);
        foreach (['2026-03-30 05:00:00 UTC', '2026-03-30 05:05:00 UTC', '2026-04-01 13:40:00 UTC'] as $time) {
            $this->travelTo(now()->parse($time));
            self::assertTrue(reset($events)->isDue($this->app), $time);
        }
    }

    public function test_a_missed_monday_is_billed_once_when_the_service_returns(): void
    {
        $id = $this->client(1000);
        $this->order($id, 300);
        $this->travelTo(now()->parse(self::MONDAY)->addDays(2));
        self::assertSame('3.00', $this->runIfDue()['collected']);

        // The week is closed. A new arrival waits for the next Monday.
        $this->order($id, 200);
        self::assertNull($this->runIfDue());
        $this->travelTo(now()->parse(self::MONDAY)->addWeek()->subSecond());
        self::assertNull($this->runIfDue());
        $this->travel(1)->second();
        self::assertSame('2.00', $this->runIfDue()['collected']);
        self::assertNull($this->runIfDue());
    }

    public function test_only_failed_clients_are_retried_after_an_otherwise_finished_run(): void
    {
        $this->fundedClientsWithOrders(3);
        $this->refuse('23514');
        try {
            self::assertSame(1, $this->runIfDue(1)['failed']);
            self::assertSame('[2]', DB::table('billing_runs')->value('pending'));
            self::assertSame(1, $this->runIfDue(1)['failed']);
        } finally {
            DB::unprepared('DROP FUNCTION refuse_client() CASCADE');
        }
        $this->order(1, 100);

        self::assertSame([
            'clients' => 1, 'issued' => 1, 'paid' => 1, 'open' => 0, 'failed' => 0, 'collected' => '1.00',
        ], $this->runIfDue());
        $this->assertDatabaseCount('invoices', 3);
        self::assertNull($this->runIfDue());
    }

    public function test_an_interrupted_run_is_still_owed(): void
    {
        $this->fundedClientsWithOrders(3);
        $this->refuse('42P01');
        try {
            self::assertFalse($this->runIfDue(1)['complete']);
            $this->assertDatabaseCount('billing_runs', 0);
        } finally {
            DB::unprepared('DROP FUNCTION refuse_client() CASCADE');
        }
        self::assertSame('3.00', $this->runIfDue()['collected']);
        self::assertNull($this->runIfDue());
    }

    public function test_a_retry_across_monday_eight_opens_a_new_checkpoint_without_rebilling(): void
    {
        $this->travelTo(now()->parse('2026-12-28 05:59:59 UTC'));
        $this->fundedClientsWithOrders(2);
        $this->refuse('23514');
        try {
            self::assertSame(1, $this->runIfDue(1)['paid']);
        } finally {
            DB::unprepared('DROP FUNCTION refuse_client() CASCADE');
        }

        $this->travelTo(now()->parse('2026-12-28 06:00:00 UTC'));
        $retry = $this->runIfDue();
        self::assertSame([1, 1, '1.00'], [$retry['issued'], $retry['paid'], $retry['collected']]);
        self::assertNull($this->runIfDue());
        self::assertSame(['[2]', '[]'], DB::table('billing_runs')->orderBy('due_at')->pluck('pending')->all());
        self::assertSame([1, 2], DB::table('invoices')->orderBy('client_id')->pluck('client_id')->all());
        self::assertSame(2, DB::table('wallet_entries')->where('kind', 'settlement')->count());
        self::assertSame(0, (int) DB::table('clients')->sum('balance_cents'));
    }

    public function test_a_new_week_scans_both_pending_clients_and_new_arrivals_after_an_outage(): void
    {
        $this->travelTo(now()->parse(self::MONDAY));
        $this->fundedClientsWithOrders(2);
        $this->refuse('23514');
        try {
            self::assertSame(1, $this->runIfDue(1)['paid']);
        } finally {
            DB::unprepared('DROP FUNCTION refuse_client() CASCADE');
        }

        $this->order(1, 200);
        $this->travel(3)->weeks();
        self::assertSame([
            'clients' => 2, 'issued' => 2, 'paid' => 1, 'open' => 1, 'failed' => 0, 'collected' => '1.00',
        ], $this->runIfDue());
        $this->assertDatabaseCount('billing_runs', 2);
        self::assertSame('[]', DB::table('billing_runs')->orderByDesc('due_at')->value('pending'));
        self::assertNull($this->runIfDue());
    }

    public function test_a_new_connection_cannot_close_the_week_after_the_billing_session_is_lost(): void
    {
        $this->travelTo(now()->parse(self::MONDAY));
        $this->fundedClientsWithOrders(2);
        // Replace the PostgreSQL session between the wallet commit and the checkpoint.
        $reconnected = false;
        Event::listen(TransactionCommitted::class, function () use (&$reconnected) {
            if (! $reconnected) {
                $reconnected = true;
                DB::reconnect();
            }
        });

        self::assertSame(['complete' => false, 'code' => 'billing_interrupted'], $this->runIfDue(1));
        self::assertTrue($reconnected);
        $this->assertDatabaseCount('billing_runs', 0);
        self::assertSame(2, DB::table('wallet_entries')->where('kind', 'settlement')->count());
        self::assertSame('0.00', $this->runIfDue()['collected']);
        $this->assertDatabaseCount('invoices', 2);
        self::assertNull($this->runIfDue());
    }

    public function test_mid_page_interruption_retries_unbilled_wallets_once(): void
    {
        $this->travelTo(now()->parse(self::MONDAY));
        $this->fundedClientsWithOrders(501);
        $interrupt = true;
        Event::listen(TransactionCommitted::class, function () use (&$interrupt) {
            if ($interrupt) {
                $interrupt = false;
                throw new \RuntimeException('Stopped after first group committed');
            }
        });

        self::assertSame(['complete' => false, 'code' => 'billing_interrupted'], $this->runIfDue(1));
        $this->assertDatabaseCount('billing_runs', 0);
        $this->assertDatabaseCount('invoices', 100);
        self::assertSame(100, DB::table('wallet_entries')->where('kind', 'settlement')->count());
        // A newly released wallet can take a payment between the two runs.
        $url = '/clients/1/top-up';
        $key = ['Idempotency-Key' => 'mid-page'];
        $this->postJson($url, ['amount' => '0.01'], $key)->assertOk()->assertJsonPath('balance', '0.01');
        self::assertSame('401.00', $this->runIfDue()['collected']);
        self::assertNull($this->runIfDue());
        $this->postJson($url, ['amount' => '0.01'], $key)->assertOk()->assertJsonPath('balance', '0.01');
        $this->assertDatabaseCount('request_receipts', 1);
        $this->assertDatabaseCount('invoices', 501);
        self::assertSame(501, DB::table('wallet_entries')->where('kind', 'settlement')->count());
        self::assertSame(1, (int) DB::table('clients')->sum('balance_cents'));
        $this->artisan('billing:reconcile')->assertSuccessful();
    }

    public function test_a_large_pending_list_is_retried_in_groups_without_billing_unrelated_clients(): void
    {
        $this->travelTo(now()->parse(self::MONDAY));
        $this->fundedClientsWithOrders(207);
        DB::table('billing_runs')->insert([
            'due_at' => WeeklyRun::dueAt()->toIso8601String(),
            'pending' => json_encode(range(2, 206), JSON_THROW_ON_ERROR),
        ]);
        $counts = [];
        Event::listen(TransactionCommitted::class, function () use (&$counts) {
            if (DB::table('billing_runs')->value('pending') !== '[]') {
                $counts[] = DB::table('invoices')->whereNotNull('paid_at')->count();
            }
        });

        self::assertSame('205.00', $this->runIfDue()['collected']);
        self::assertSame([100, 200, 205], $counts);
        self::assertSame([1, 207], DB::table('orders')->whereNull('invoice_id')->orderBy('client_id')->pluck('client_id')->all());
        self::assertNull($this->runIfDue());
    }

    public function test_a_second_scheduler_leaves_a_running_job_alone(): void
    {
        $this->fundedClientsWithOrders(1);
        config(['database.connections.other' => config('database.connections.pgsql')]);
        $lock = (new \ReflectionClassConstant(WeeklyRun::class, 'LOCK'))->getValue();
        DB::connection('other')->select('SELECT pg_advisory_lock(?)', [$lock]);
        self::assertNull($this->runIfDue());
        $this->assertDatabaseCount('invoices', 0);

        // A killed process loses its connection, and the lock goes with it.
        DB::purge('other');
        for ($i = 0; $i < 50 && DB::table('invoices')->count() === 0; $i++) {
            $this->runIfDue();
            usleep(20_000);
        }
        $this->assertDatabaseCount('invoices', 1);
    }
}
