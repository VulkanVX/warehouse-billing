<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Billing\InvoiceBatch;
use App\Billing\WeeklyRun;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class LeanSettlementTest extends TestCase
{
    public function test_lean_billing_bounds_the_payment_update_to_locked_wallets_and_keeps_top_ups_unchanged(): void
    {
        $this->client(); // Make wallet and invoice IDs different.
        $a = $this->client(600);
        $b = $this->client();
        $c = $this->client(700);
        $this->order($a, 100);
        $this->order($b, 200);
        $this->order($c, 300);
        $updates = [];
        DB::listen(static function ($query) use (&$updates): void {
            if (str_starts_with($query->sql, 'UPDATE invoices SET paid_at')) {
                $updates[] = $query->bindings;
            }
        });

        $weekly = getenv('TPE_WEEKLY');
        try {
            putenv('TPE_WEEKLY=1');
            $run = app(WeeklyRun::class)->run();
            self::assertSame(2, $run['paid']);
            self::assertSame(1, $run['open']);
            self::assertSame('4.00', $run['collected']);
            self::assertSame([['{1,3}', '{'.$a.','.$b.','.$c.'}']], $updates);
            self::assertNull(app(WeeklyRun::class)->run());

            $this->postJson("/clients/$b/top-up", ['amount' => 2])->assertOk()
                ->assertJsonPath('settled_invoice_ids', [2]);
            self::assertSame(['{2}'], $updates[1]);

            $this->order($a, 100);
            self::assertSame(1, app(InvoiceBatch::class)->execute([$a])['paid']);
            self::assertSame(['{4}'], $updates[2]);
            self::assertSame([0, 400, 0, 400], DB::table('clients')->orderBy('id')->pluck('balance_cents')->all());
        } finally {
            putenv($weekly === false ? 'TPE_WEEKLY' : 'TPE_WEEKLY='.$weekly);
        }
    }
}
