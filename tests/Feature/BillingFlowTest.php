<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Shared\ClientTransaction;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class BillingFlowTest extends TestCase
{
    private function bill(): array
    {
        $code = Artisan::call('invoices:generate', ['--json' => true]);
        $output = Artisan::output();
        self::assertSame(0, $code, $output);

        return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_demo_and_repeated_setup_preserve_the_same_financial_history(): void
    {
        $this->seed();
        self::assertSame(16200, (int) DB::table('clients')->sum('balance_cents'));
        $first = $this->bill();
        foreach (['clients' => 3, 'issued' => 3, 'paid' => 2, 'open' => 1, 'failed' => 0, 'collected' => '47.00'] as $key => $value) {
            self::assertSame($value, $first[$key], $key);
        }
        self::assertSame('0.00', $this->bill()['collected']);
        self::assertSame([6500, 5000, 0, 0], DB::table('clients')->orderBy('id')->pluck('balance_cents')->all());
        self::assertSame(4, DB::table('orders')->whereNotNull('invoice_id')->count());
        self::assertSame(0, DB::table('orders')->where('status', '<>', 'arrived')->whereNotNull('invoice_id')->count());

        $invoiceId = DB::table('invoices')->where('client_id', 2)->value('id');
        $this->postJson('/clients/2/top-up', ['amount' => 30], ['Idempotency-Key' => 'demo-30'])
            ->assertOk()->assertJsonPath('balance', '0.00')->assertJsonPath('settled_invoice_ids', [$invoiceId]);
        $this->seed();
        $this->postJson('/clients/2/top-up', ['amount' => '30.00'], ['Idempotency-Key' => 'demo-30'])
            ->assertOk()->assertJsonPath('balance', '0.00');
        self::assertSame('0.00', $this->bill()['collected']);
        $this->assertDatabaseCount('invoices', 3);
        $this->assertDatabaseCount('wallet_entries', 7);
        self::assertSame(6500, (int) DB::table('clients')->sum('balance_cents'));
        self::assertSame(-12700, (int) DB::table('wallet_entries')->whereNotNull('invoice_id')->sum('delta_cents'));
    }

    public function test_seed_can_be_retried_after_a_rollback_consumed_sequence_values(): void
    {
        DB::beginTransaction();
        try {
            $this->seed();
        } finally {
            DB::rollBack();
        }
        $this->assertDatabaseCount('clients', 0);
        $this->assertDatabaseCount('seed_markers', 0);
        $this->seed();
        $this->getJson('/clients/1')->assertOk()->assertJsonPath('balance', '100.00');
        self::assertSame(5, $this->client());
    }

    public function test_no_work_and_later_arrivals(): void
    {
        self::assertSame(0, $this->bill()['clients']);
        $id = $this->client();
        $pending = $this->order($id, 100, 'ordered');
        $problem = $this->order($id, 200, 'problem');
        self::assertSame(0, $this->bill()['issued']);
        DB::table('orders')->where('id', $pending)->update(['status' => 'arrived']);
        self::assertSame(1, $this->bill()['issued']);
        DB::table('orders')->where('id', $problem)->update(['status' => 'arrived']);
        self::assertSame(1, $this->bill()['issued']);
        self::assertSame(0, $this->bill()['issued']);
        self::assertSame([100, 200], DB::table('invoices')->orderBy('id')->pluck('total_cents')->all());
        $this->assertDatabaseCount('wallet_entries', 0);
    }

    public function test_oldest_unaffordable_invoice_blocks_smaller_invoices_but_never_reserves_money(): void
    {
        $id = $this->client(5000);
        foreach ([8000, 2000] as $cents) {
            $this->order($id, $cents);
            $this->bill();
        }
        $this->assertDatabaseCount('wallet_entries', 1);
        $this->postJson("/clients/$id/charge", ['amount' => 10])->assertOk()->assertJsonPath('balance', '40.00');
        $this->postJson("/clients/$id/top-up", ['amount' => 30])->assertOk()
            ->assertJsonPath('balance', '70.00')->assertJsonPath('settled_invoice_ids', []);
        $this->postJson("/clients/$id/top-up", ['amount' => '9.99'])->assertOk()
            ->assertJsonPath('balance', '79.99')->assertJsonPath('settled_invoice_ids', []);
        $this->postJson("/clients/$id/top-up", ['amount' => '15.01'])->assertOk()
            ->assertJsonPath('balance', '15.00')->assertJsonCount(1, 'settled_invoice_ids');
        $this->assertDatabaseHas('invoices', ['total_cents' => 2000, 'paid_at' => null]);
    }

    public function test_one_credit_settles_several_invoices_in_issue_order_and_stops_at_first_gap(): void
    {
        $id = $this->client(1000);
        foreach ([3000, 4000, 6000] as $cents) {
            $this->order($id, $cents);
            $this->bill();
        }
        $ids = DB::table('invoices')->orderBy('id')->pluck('id')->all();
        $this->postJson("/clients/$id/top-up", ['amount' => 80])->assertOk()
            ->assertJsonPath('balance', '20.00')->assertJsonPath('settled_invoice_ids', [$ids[0], $ids[1]]);
        self::assertSame([1000, 8000, -3000, -4000], DB::table('wallet_entries')->orderBy('id')->pluck('delta_cents')->all());
        $this->assertDatabaseHas('invoices', ['id' => $ids[2], 'paid_at' => null]);
    }

    public function test_existing_imports_with_tied_dates_settle_in_id_order_without_new_arrivals(): void
    {
        $id = $this->client(2500);
        $ids = app(ClientTransaction::class)->run($id, function () use ($id): array {
            $ids = [];
            foreach ([2000, 1000] as $amount) {
                $invoice = DB::table('invoices')->insertGetId([
                    'client_id' => $id, 'total_cents' => $amount, 'issued_at' => '2025-01-01 10:00:00+00',
                ]);
                $ids[] = $invoice;
                DB::table('orders')->where('id', $this->order($id, $amount))->update(['invoice_id' => $invoice]);
            }

            return $ids;
        });
        $this->getJson("/clients/$id")->assertJsonPath('balance', '25.00')->assertJsonPath('invoices.0.id', $ids[1]);
        $this->postJson("/clients/$id/charge", ['amount' => 26])->assertStatus(409);
        $this->assertDatabaseCount('wallet_entries', 1);
        $result = $this->bill();
        self::assertSame(0, $result['issued']);
        self::assertSame('20.00', $result['collected']);
        $this->assertDatabaseHas('wallet_entries', ['invoice_id' => $ids[0], 'balance_after_cents' => 500]);
        $this->assertDatabaseHas('invoices', ['id' => $ids[1], 'paid_at' => null]);
    }

    public function test_history_is_client_scoped_and_cursor_is_stable_across_new_arrivals(): void
    {
        $a = $this->client(1000);
        $b = $this->client(1000);
        $first = [$this->order($a, 300), $this->order($a, 400)];
        $this->order($b, 700);
        $this->bill();
        $second = $this->order($a, 400);
        $this->bill();
        $url = "/clients/$a";
        $page = $this->getJson("$url?limit=1")->assertOk()
            ->assertJsonStructure(['invoices' => [['id', 'number', 'issued_at', 'order_ids', 'status', 'total']]])
            ->assertJsonCount(1, 'invoices')->assertJsonPath('invoices.0.status', 'open')
            ->assertJsonPath('invoices.0.order_ids', [$second]);
        $cursor = $page->json('next_cursor');
        self::assertIsString($cursor);
        $this->order($a, 100);
        $this->bill();
        $query = http_build_query(['limit' => 1, 'cursor' => $cursor]);
        $this->getJson("$url?$query")->assertOk()->assertJsonPath('next_cursor', null)
            ->assertJsonPath('invoices.0.status', 'paid')->assertJsonPath('invoices.0.total', '7.00')
            ->assertJsonPath('invoices.0.order_ids', $first);
        $this->getJson("/clients/$b?$query")->assertStatus(422);
        foreach (['limit=0', 'limit=101', 'cursor=invalid'] as $bad) {
            $this->getJson("$url?$bad")->assertStatus(422);
        }
    }
}
