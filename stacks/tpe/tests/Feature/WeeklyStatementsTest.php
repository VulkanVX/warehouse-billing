<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Billing\InvoiceBatch;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class WeeklyStatementsTest extends TestCase
{
    public function test_weekly_statements_rebind_every_group_and_recover_after_rollback(): void
    {
        $old = getenv('TPE_WEEKLY');
        try {
            putenv('TPE_WEEKLY=1');
            $pdo = DB::connection()->getPdo();
            $billing = app(InvoiceBatch::class)->scheduled($pdo);
            $this->fundedClientsWithOrders(14);
            for ($id = 1; $id <= 12; ++$id) {
                $part = $billing->execute([$id], true);
                self::assertSame([1, 1, '1.00'], [$part['issued'], $part['paid'], $part['collected']]);
            }
            $plans = DB::select("SELECT generic_plans + custom_plans AS uses
                FROM pg_prepared_statements WHERE statement LIKE 'WITH picked AS%'
                OR statement LIKE 'WITH locked AS%'");
            self::assertCount(2, $plans);
            foreach ($plans as $plan) {
                self::assertGreaterThanOrEqual(12, $plan->uses);
            }
            DB::beginTransaction();
            try {
                self::assertSame(1, $billing->execute([13], true)['paid']);
            } finally {
                DB::rollBack();
            }
            $this->assertDatabaseMissing('invoices', ['client_id' => 13]);
            $this->assertDatabaseHas('clients', ['id' => 13, 'balance_cents' => 100]);
            self::assertSame('2.00', $billing->execute([13, 14], true)['collected']);
            self::assertSame(0, $billing->execute(range(1, 14), true)['issued']);
            $this->assertDatabaseCount('invoices', 14);
            $this->assertDatabaseCount('wallet_entries', 28);
        } finally {
            putenv($old === false ? 'TPE_WEEKLY' : 'TPE_WEEKLY='.$old);
        }
    }
}
