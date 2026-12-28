<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Billing\InvoiceBatch;
use App\Shared\EurAmount;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class QueryBehaviorTest extends TestCase
{
    public function test_top_up_skips_settlement_sql_once_this_clients_invoices_are_paid(): void
    {
        $id = $this->client();
        $this->order($this->client(), 100); // Another wallet still owes money throughout.
        foreach ([200, 100] as $cents) {
            $this->order($id, $cents);
            $this->artisan('invoices:generate')->assertSuccessful();
        }
        $oldestFirst = DB::table('invoices')->where('client_id', $id)->orderBy('id')->pluck('id')->all();

        // Count only the settlement statement, independent of other request queries.
        $settlements = 0;
        DB::listen(static function ($query) use (&$settlements): void {
            if (str_contains($query->sql, "'settlement'")) {
                $settlements++;
            }
        });

        $url = "/clients/$id/top-up";
        $this->postJson($url, ['amount' => 3])->assertOk()
            ->assertJsonPath('settled_invoice_ids', $oldestFirst)->assertJsonPath('balance', '0.00');
        self::assertSame(1, $settlements);
        $this->postJson($url, ['amount' => 1])->assertOk()
            ->assertJsonPath('settled_invoice_ids', [])->assertJsonPath('balance', '1.00');
        self::assertSame(1, $settlements);
    }

    public function test_replay_counts_blocked_invoices_without_writes_and_never_skips_new_orders(): void
    {
        $id = $this->client(500);
        foreach ([800, 200] as $cents) {
            $this->order($id, $cents);
            $this->artisan('invoices:generate')->assertSuccessful();
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        self::assertSame(0, Artisan::call('invoices:generate', ['--json' => true]));
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        self::assertCount(1, $queries);
        self::assertSame([
            'clients' => 1, 'issued' => 0, 'paid' => 0, 'open' => 2, 'failed' => 0, 'collected' => '0.00',
        ], json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR));

        $this->order($id, 100);
        self::assertSame(['issued' => 1, 'paid' => 0, 'open' => 3, 'collected' => '0.00'],
            app(InvoiceBatch::class)->execute([$id]));
        $this->assertDatabaseCount('wallet_entries', 1);
    }

    public function test_billing_counts_invoices_beyond_a_blocked_settlement_page(): void
    {
        $id = $this->client(100);
        DB::unprepared(<<<SQL
            INSERT INTO invoices (client_id, total_cents)
            SELECT $id, 100 FROM generate_series(1, 66);
            INSERT INTO orders (client_id, amount_cents, status, invoice_id)
            SELECT client_id, 100, 'arrived', id FROM invoices;
            SQL);
        self::assertSame(['issued' => 0, 'paid' => 1, 'open' => 65, 'collected' => '1.00'],
            app(InvoiceBatch::class)->execute([$id]));
    }

    public function test_candidates_can_shrink_across_a_500_client_boundary(): void
    {
        $this->fundedClientsWithOrders(501);

        $this->artisan('invoices:generate')->assertSuccessful();
        $this->assertDatabaseCount('invoices', 501);
        self::assertSame(501, DB::table('invoices')->whereNotNull('paid_at')->count());
        self::assertSame(0, DB::table('orders')->whereNull('invoice_id')->count());
    }

    public function test_query_count_is_independent_of_order_count_and_reads_use_one_snapshot(): void
    {
        $counts = [];
        foreach ([1, 100, 1000] as $n) {
            $id = $this->client($n);
            DB::statement("INSERT INTO orders (client_id, amount_cents, status)
                SELECT ?, 1, 'arrived' FROM generate_series(1, ?::int)", [$id, $n]);
            DB::enableQueryLog();
            DB::flushQueryLog();
            $result = app(InvoiceBatch::class)->execute([$id]);
            $counts[] = count(DB::getQueryLog());
            DB::flushQueryLog();
            $this->getJson("/clients/$id")->assertOk()->assertJsonCount($n, 'invoices.0.order_ids');
            self::assertCount(1, DB::getQueryLog());
            DB::disableQueryLog();
            self::assertSame(EurAmount::format($n), $result['collected']);
        }

        self::assertCount(1, array_unique($counts));
        self::assertLessThanOrEqual(10, max($counts));
    }

    public function test_oldest_first_payments_and_history_cross_page_boundaries(): void
    {
        $id = $this->client();
        DB::unprepared(<<<SQL
            INSERT INTO invoices (client_id, total_cents, issued_at)
            SELECT $id, 1, '2026-03-01 10:00:00+00' FROM generate_series(1, 130);
            INSERT INTO orders (client_id, amount_cents, status, invoice_id)
            SELECT client_id, 1, 'arrived', id FROM invoices;
            SQL);

        $this->postJson("/clients/$id/top-up", ['amount' => '1.29'])->assertOk()
            ->assertJsonPath('settled_invoice_ids', range(1, 129))->assertJsonPath('balance', '0.00');
        $this->assertDatabaseHas('invoices', ['id' => 130, 'paid_at' => null]);

        $url = "/clients/$id";
        $ids = [];
        do {
            $page = $this->getJson($url)->assertOk()->json();
            array_push($ids, ...array_column($page['invoices'], 'id'));
            $url = "/clients/$id?cursor=".$page['next_cursor'];
        } while ($page['next_cursor'] !== null && count($ids) <= 130);

        self::assertSame(range(130, 1), $ids);
    }

    public function test_reconciliation_flags_manual_balance_drift_without_rewriting_history(): void
    {
        $id = $this->client(100);
        DB::beginTransaction();
        try {
            DB::table('clients')->where('id', $id)->update(['balance_cents' => 101]);
            $this->artisan('billing:reconcile')->assertFailed();
            $this->assertDatabaseHas('clients', ['id' => $id, 'balance_cents' => 101]);
        } finally {
            DB::rollBack();
        }
        $this->artisan('billing:reconcile')->assertSuccessful();
    }
}
