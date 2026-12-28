<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Shared\ClientTransaction;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PaymentReadPathTest extends TestCase
{
    public function test_both_read_paths_share_exact_replies_and_conflicts(): void
    {
        $old = getenv('TPE_PACED_HTTP');
        try {
            foreach ([0, 1] as $start) {
                putenv('TPE_PACED_HTTP='.$start);
                $id = $this->client(100);
                $url = "/clients/$id/charge";
                $key = ['Idempotency-Key' => "order'42"];
                $paid = $this->postJson($url, ['amount' => 1], $key)->assertOk();
                $other = ['Idempotency-Key' => 'order-42'];
                $declined = $this->postJson($url, ['amount' => 1], $other)->assertStatus(409);

                putenv('TPE_PACED_HTTP='.(1 - $start));
                $this->postJson("/clients/$id/top-up", ['amount' => 2])->assertOk();
                self::assertSame($paid->getContent(), $this->postJson($url, ['amount' => 1], $key)->assertOk()->getContent());
                self::assertSame($declined->getContent(), $this->postJson($url, ['amount' => 1], $other)->assertStatus(409)->getContent());
                $this->postJson($url, ['amount' => 2], $key)->assertStatus(409)->assertJsonPath('code', 'idempotency_conflict');
                $this->assertDatabaseHas('clients', ['id' => $id, 'balance_cents' => 200]);
            }
            $this->assertDatabaseCount('request_receipts', 4);
            $this->assertDatabaseCount('wallet_entries', 6);
        } finally {
            putenv($old === false ? 'TPE_PACED_HTTP' : 'TPE_PACED_HTTP='.$old);
        }
    }

    public function test_only_single_waiting_locks_use_the_scalar_query(): void
    {
        $old = getenv('TPE_PACED_HTTP');
        $tx = app(ClientTransaction::class);
        $a = $this->client();
        $b = $this->client();
        $ids = static fn (array $rows) => array_column($rows, 'id');
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            putenv('TPE_PACED_HTTP=1');
            self::assertSame([$a], $tx->runMany([$a], $ids));
            self::assertSame([$a], $tx->runMany([$a], $ids, true));
            self::assertSame([$a, $b], $tx->runMany([$b, $a], $ids));
            $locks = array_values(array_filter(array_column(DB::getQueryLog(), 'query'),
                static fn (string $sql) => str_contains($sql, 'FOR NO KEY UPDATE')));
            self::assertCount(3, $locks);
            self::assertStringContainsString('WHERE id = ? FOR NO KEY UPDATE', $locks[0]);
            self::assertStringContainsString('ORDER BY id FOR NO KEY UPDATE SKIP LOCKED', $locks[1]);
            self::assertStringContainsString('ORDER BY id FOR NO KEY UPDATE', $locks[2]);
        } finally {
            DB::disableQueryLog();
            putenv($old === false ? 'TPE_PACED_HTTP' : 'TPE_PACED_HTTP='.$old);
        }
    }
}
