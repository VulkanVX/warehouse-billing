<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class WalletSettlementTest extends TestCase
{
    public function test_a_mismatched_stored_credit_or_debit_rolls_back_the_whole_top_up(): void
    {
        $id = $this->client();
        $this->order($id, 200);
        $this->artisan('invoices:generate')->assertSuccessful();
        $url = "/clients/$id/top-up";
        $key = ['Idempotency-Key' => 'retry-after-mismatch'];

        // Simulate a database writer changing the credited €3 or the remaining €1.
        foreach ([300, 100] as $balance) {
            DB::unprepared(<<<SQL
                CREATE FUNCTION shift_balance() RETURNS trigger LANGUAGE plpgsql AS
                'BEGIN NEW.balance_cents := NEW.balance_cents + 1; RETURN NEW; END;';
                CREATE TRIGGER shift_balance BEFORE UPDATE ON clients
                FOR EACH ROW WHEN (NEW.balance_cents = $balance) EXECUTE FUNCTION shift_balance();
                SQL);
            try {
                $this->postJson($url, ['amount' => 3], $key)->assertStatus(500);
                $this->assertDatabaseHas('clients', ['id' => $id, 'balance_cents' => 0]);
                $this->assertDatabaseHas('invoices', ['client_id' => $id, 'paid_at' => null]);
                $this->assertDatabaseCount('wallet_entries', 0);
                $this->assertDatabaseCount('request_receipts', 0);
            } finally {
                DB::unprepared('DROP FUNCTION shift_balance() CASCADE');
            }
        }

        $this->postJson($url, ['amount' => 3], $key)->assertOk()
            ->assertJsonPath('balance', '1.00')->assertJsonCount(1, 'settled_invoice_ids');
        $this->getJson("/clients/$id")->assertOk()->assertJsonPath('balance', '1.00');
    }
}
