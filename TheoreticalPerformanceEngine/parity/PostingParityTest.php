<?php

declare(strict_types=1);

namespace Tests\Parity;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PostingParityTest extends TestCase
{
    /** SQL inside tpe.post is visible to pg_stat_statements with track=all. */
    private function calls(bool $nested, string $pattern): int
    {
        return (int) DB::scalar(<<<'SQL'
            SELECT coalesce(sum(calls), 0)
            FROM pg_stat_statements
            WHERE dbid = (SELECT oid FROM pg_database WHERE datname=current_database())
              AND toplevel = ? AND lower(ltrim(query)) LIKE ?
            SQL, [!$nested, $pattern], false);
    }

    public function test_charge_uses_the_function_and_respects_the_callers_rollback(): void
    {
        $id = $this->client(1000);
        $before = $this->calls(false, 'select * from tpe.post(%');
        DB::beginTransaction();
        try {
            $this->postJson("/clients/$id/charge", ['amount' => 3], ['Idempotency-Key' => 'rollback'])
                ->assertOk()->assertJsonPath('balance', '7.00');
            $this->assertDatabaseCount('request_receipts', 1);
            $this->assertDatabaseCount('wallet_entries', 2);
            self::assertSame(1, DB::transactionLevel());
        } finally {
            DB::rollBack();
        }
        self::assertSame($before + 1, $this->calls(false, 'select * from tpe.post(%'));
        $this->assertDatabaseHas('clients', ['id' => $id, 'balance_cents' => 1000]);
        $this->assertDatabaseCount('wallet_entries', 1);
        $this->assertDatabaseCount('request_receipts', 0);
    }

    public function test_paid_wallet_skips_settlement_inserts_inside_postgresql(): void
    {
        $id = $this->client();
        $this->order($this->client(), 100);
        foreach ([200, 100] as $cents) {
            $this->order($id, $cents);
            $this->artisan('invoices:generate')->assertSuccessful();
        }
        $ids = DB::table('invoices')->where('client_id', $id)->orderBy('id')->pluck('id')->all();
        $url = "/clients/$id/top-up";
        $before = $this->calls(false, 'select * from tpe.post(%');
        $inserts = fn () => $this->calls(true, 'insert into wallet_entries%invoice_id%');
        $initial = $inserts();
        $this->postJson($url, ['amount' => 3])->assertOk()
            ->assertJsonPath('settled_invoice_ids', $ids)->assertJsonPath('balance', '0.00');
        // tpe.post issues one settlement INSERT per invoice.
        self::assertSame($initial + 2, $inserts());
        $this->postJson($url, ['amount' => 1])->assertOk()
            ->assertJsonPath('settled_invoice_ids', [])->assertJsonPath('balance', '1.00');
        self::assertSame($initial + 2, $inserts());
        self::assertSame($before + 2, $this->calls(false, 'select * from tpe.post(%'));
        self::assertSame(2, DB::table('wallet_entries')->where('kind', 'settlement')->count());
        self::assertSame(1, DB::table('invoices')->whereNull('paid_at')->count());
    }
}
