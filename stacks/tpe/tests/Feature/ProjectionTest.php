<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Shared\ClientTransaction;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ProjectionTest extends TestCase
{
    private function assertRejected(Closure $write, string $state = '23514'): void
    {
        try {
            DB::transaction($write);
            self::fail('PostgreSQL accepted an invalid invoice-line change.');
        } catch (QueryException $error) {
            self::assertSame($state, (string) $error->getCode());
        }
    }

    private function assertProjection(int $client, int $invoice, array $ids): void
    {
        $actual = DB::table('orders')->where('invoice_id', $invoice)->orderBy('id')->get();
        self::assertSame($ids, $actual->pluck('id')->all());
        self::assertSame([$client], $actual->pluck('client_id')->unique()->values()->all());
        $stored = DB::table('invoice_lines')->where('invoice_id', $invoice)
            ->selectRaw('to_json(order_ids) AS ids')->sole();
        self::assertSame($ids, json_decode($stored->ids, true, flags: JSON_THROW_ON_ERROR));
        $this->getJson("/clients/$client")->assertOk()
            ->assertJsonPath('invoices.0.id', $invoice)
            ->assertJsonPath('invoices.0.order_ids', $ids);
    }

    public function test_one_statement_mixing_updated_and_inserted_orders_produces_one_complete_projection(): void
    {
        $client = $this->client();
        DB::statement("INSERT INTO orders (id, client_id, status, amount_cents) VALUES (40, ?, 'arrived', 120)", [$client]);
        $invoice = app(ClientTransaction::class)->run($client, function () use ($client): int {
            DB::statement("SET LOCAL tpe.guard_keys = 'off'");
            $id = DB::table('invoices')->insertGetId(['client_id' => $client, 'total_cents' => 300]);
            // Both transition tables describe the same invoice. Their individual
            // subtotals are partial. The complete statement must be checked once.
            DB::statement(<<<'SQL'
                WITH attached AS (
                    UPDATE orders SET invoice_id = ? WHERE id = 40
                    RETURNING client_id, invoice_id
                )
                INSERT INTO orders (id, client_id, status, amount_cents, invoice_id)
                SELECT 10, client_id, 'arrived', 180, invoice_id FROM attached
                SQL, [$id]);

            return $id;
        });

        $this->assertDatabaseCount('invoice_lines', 1);
        $this->assertProjection($client, $invoice, [10, 40]);
        $this->postJson("/clients/$client/top-up", ['amount' => 3])->assertOk()
            ->assertJsonPath('settled_invoice_ids', [$invoice])->assertJsonPath('balance', '0.00');
        $this->assertProjection($client, $invoice, [10, 40]);
    }

    public function test_multi_owner_import_keeps_exact_order_ids_and_rejects_cross_owner_links(): void
    {
        $a = $this->client();
        $b = $this->client();
        [$first, $second] = app(ClientTransaction::class)->runMany([$a, $b], function () use ($a, $b): array {
            $first = DB::table('invoices')->insertGetId(['client_id' => $a, 'total_cents' => 300]);
            $second = DB::table('invoices')->insertGetId(['client_id' => $b, 'total_cents' => 700]);
            DB::statement(<<<'SQL'
                INSERT INTO orders (id, client_id, status, amount_cents, invoice_id) VALUES
                    (40, ?, 'arrived', 300, ?), (30, ?, 'arrived', 200, ?),
                    (20, ?, 'arrived', 400, ?), (10, ?, 'arrived', 100, ?)
                SQL, [$b, $second, $a, $first, $b, $second, $a, $first]);

            return [$first, $second];
        });

        $foreign = $this->order($a, 700);
        $this->assertRejected(fn () => DB::table('orders')->where('id', $foreign)
            ->update(['invoice_id' => $second]), '23503');
        $this->assertDatabaseHas('orders', ['id' => $foreign, 'invoice_id' => null]);
        $this->assertDatabaseCount('invoice_lines', 2);
        $this->assertProjection($a, $first, [10, 30]);
        $this->assertProjection($b, $second, [20, 40]);
    }

    public function test_a_late_batch_equal_to_the_invoice_total_cannot_replace_the_first_batch(): void
    {
        $client = $this->client();
        $first = $this->order($client, 300);
        $this->artisan('invoices:generate')->assertSuccessful();
        $invoice = DB::table('invoices')->sole()->id;
        $late = [$this->order($client, 100), $this->order($client, 200)];
        $this->assertRejected(function () use ($late, $invoice) {
            DB::statement("SET LOCAL tpe.guard_keys = 'on'");
            DB::table('orders')->whereIn('id', $late)->update(['invoice_id' => $invoice]);
        });
        $this->assertProjection($client, $invoice, [$first]);
        self::assertSame(2, DB::table('orders')->whereNull('invoice_id')->count());
        $this->artisan('invoices:generate')->assertSuccessful();
        $this->assertDatabaseCount('invoice_lines', 2);
        $this->getJson("/clients/$client")->assertOk()
            ->assertJsonPath('invoices.0.order_ids', $late)->assertJsonPath('invoices.1.order_ids', [$first]);
    }

    public function test_projection_is_immutable_and_orders_cannot_be_truncated_under_an_invoice(): void
    {
        $client = $this->client(300);
        $line = $this->order($client, 300);
        $this->artisan('invoices:generate')->assertSuccessful();
        $invoice = DB::table('invoices')->sole()->id;
        foreach ([
            'INSERT INTO invoice_lines (invoice_id, order_ids) VALUES (-10, ARRAY[1]::bigint[])',
            'UPDATE invoice_lines SET order_ids = ARRAY[999]::bigint[]',
            'DELETE FROM invoice_lines',
            'TRUNCATE invoice_lines',
            'TRUNCATE orders',
        ] as $sql) {
            $this->assertRejected(fn () => DB::statement($sql));
            $this->assertProjection($client, $invoice, [$line]);
        }
        $this->assertDatabaseCount('invoice_lines', 1);
        $this->assertDatabaseCount('wallet_entries', 2);
        $this->assertDatabaseHas('clients', ['id' => $client, 'balance_cents' => 0]);
    }
}
