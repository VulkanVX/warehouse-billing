<?php

declare(strict_types=1);

namespace Tests\Parity;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class OldestLockTest extends TestCase
{
    public function test_small_credit_does_not_lock_or_skip_an_unaffordable_oldest_invoice(): void
    {
        $id = $this->client(5000);
        foreach ([8000, 500] as $cents) {
            $this->order($id, $cents);
            $this->artisan('invoices:generate')->assertSuccessful();
        }

        $ids = DB::table('invoices')->where('client_id', $id)->orderBy('id')->pluck('id')->all();
        self::assertCount(2, $ids);
        config(['database.connections.holder' => config('database.connections.pgsql')]);
        $holder = DB::connection('holder');
        self::assertSame('warehouse_test', $holder->scalar('SELECT current_database()'));
        self::assertNotSame(DB::scalar('SELECT pg_backend_pid()'), $holder->scalar('SELECT pg_backend_pid()'));
        $holder->beginTransaction();
        try {
            $held = $holder->table('invoices')->where('id', $ids[0])->lockForUpdate()->first();
            self::assertSame(8000, $held->total_cents);

            // The holder stays open until after the credit. Waiting would give 503.
            $post = fn () => $this->postJson("/clients/$id/top-up", ['amount' => 10],
                ['Idempotency-Key' => 'partial']);
            $response = $post()->assertOk()->assertJsonPath('balance', '60.00')
                ->assertJsonPath('settled_invoice_ids', []);
            self::assertSame($response->getContent(), $post()->assertOk()->getContent());
            self::assertSame(2, DB::table('invoices')->whereNull('paid_at')->count());
            $this->assertDatabaseCount('request_receipts', 1);
            $this->assertDatabaseCount('wallet_entries', 2);
        } finally {
            $holder->rollBack();
            DB::purge('holder');
        }

        $this->postJson("/clients/$id/top-up", ['amount' => 20])->assertOk()
            ->assertJsonPath('balance', '0.00')->assertJsonPath('settled_invoice_ids', [$ids[0]]);
        $this->assertDatabaseHas('invoices', ['id' => $ids[1], 'paid_at' => null]);
    }
}
