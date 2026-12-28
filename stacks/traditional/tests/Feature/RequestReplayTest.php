<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class RequestReplayTest extends TestCase
{
    private const KEY = ['Idempotency-Key' => 'order-42'];

    public static function lostConfirmations(): iterable
    {
        yield 'charge' => ['charge', 500, 200, 2];
        yield 'top-up and settlement' => ['top-up', 0, 200, 2];
        yield 'declined charge' => ['charge', 0, 409, 0];
    }

    #[DataProvider('lostConfirmations')]
    public function test_key_recovers_the_committed_reply_when_commit_confirmation_is_lost(
        string $operation, int $opening, int $status, int $entries,
    ): void {
        $id = $this->client($opening);
        if ($operation === 'top-up') {
            $this->order($id, 500);
            $this->artisan('invoices:generate')->assertSuccessful();
        }

        // Laravel fires this just before PDO::commit(). Commit for real, then
        // inject the lost acknowledgement before Laravel can report success.
        $original = DB::connection();
        Event::listen(TransactionCommitting::class, static function (TransactionCommitting $event) use ($original): void {
            if ($event->connection === $original) {
                $original->getPdo()->commit();
                $lost = new PDOException('Commit acknowledgement lost');
                $lost->errorInfo = ['08007'];
                throw $lost;
            }
        });

        $send = fn () => $this->postJson("/clients/$id/$operation", ['amount' => 5], self::KEY);
        $send()->assertStatus(503)->assertJsonPath('code', 'service_unavailable');
        DB::purge();

        // Read from a new connection before retrying to prove the commit survived.
        $receipt = DB::table('request_receipts')->sole();
        self::assertSame($status, $receipt->status);
        $this->assertDatabaseCount('wallet_entries', $entries);
        $this->assertDatabaseHas('clients', ['id' => $id, 'balance_cents' => 0]);

        // Change the balance so recomputing the response would be observable.
        $this->postJson("/clients/$id/top-up", ['amount' => 5])->assertOk();
        $replay = $send()->assertStatus($status)->assertJsonPath('balance', '0.00');
        self::assertSame($receipt->response_body, $replay->getContent());
        $this->assertDatabaseCount('request_receipts', 1);
        $this->assertDatabaseCount('wallet_entries', $entries + 1);
        $this->assertDatabaseHas('clients', ['id' => $id, 'balance_cents' => 500]);
    }

    public function test_key_is_scoped_to_client_and_fingerprints_operation_and_cents(): void
    {
        $a = '/clients/'.$this->client();
        $b = '/clients/'.$this->client(100);
        $first = $this->postJson("$a/top-up", ['amount' => 15], self::KEY)->assertOk();
        $repeat = $this->postJson("$a/top-up", ['amount' => '15.00'], self::KEY)->assertOk();
        self::assertSame($first->getContent(), $repeat->getContent());
        $this->postJson("$a/top-up", ['amount' => 16], self::KEY)->assertStatus(409)->assertJsonPath('code', 'idempotency_conflict');
        $this->postJson("$a/charge", ['amount' => 15], self::KEY)->assertStatus(409)->assertJsonPath('code', 'idempotency_conflict');
        $this->postJson("$b/top-up", ['amount' => 15], self::KEY)->assertOk()->assertJsonPath('balance', '16.00');
        $this->assertDatabaseCount('request_receipts', 2);
        $this->assertDatabaseCount('wallet_entries', 3);
    }

    public function test_decline_replay_after_credit_requires_a_new_intent_to_charge(): void
    {
        $url = '/clients/'.$this->client();
        $first = $this->postJson("$url/charge", ['amount' => 5], self::KEY)->assertStatus(409);
        $this->postJson("$url/top-up", ['amount' => 5])->assertOk();
        $retry = $this->postJson("$url/charge", ['amount' => 5], self::KEY)->assertStatus(409);
        self::assertSame($first->getContent(), $retry->getContent());
        $this->postJson("$url/charge", ['amount' => 5], ['Idempotency-Key' => 'new'])
            ->assertOk()->assertJsonPath('balance', '0.00');
        $this->assertDatabaseCount('wallet_entries', 2);
    }

    public function test_distinct_and_unkeyed_requests_can_have_equal_amounts(): void
    {
        $url = '/clients/'.$this->client();
        foreach ([self::KEY, ['Idempotency-Key' => 'another'], [], []] as $headers) {
            $this->postJson("$url/top-up", ['amount' => 5], $headers)->assertOk();
        }
        $this->getJson($url)->assertJsonPath('balance', '20.00');
        $this->assertDatabaseCount('request_receipts', 2);
        $this->assertDatabaseCount('wallet_entries', 4);
    }

    public function test_invalid_inputs_claim_no_key(): void
    {
        $url = '/clients/'.$this->client().'/top-up';
        foreach (['', 'a b', 'a,b', str_repeat('a', 129)] as $bad) {
            $this->postJson($url, ['amount' => 1], ['Idempotency-Key' => $bad])->assertStatus(400);
        }
        $this->postJson($url, ['amount' => -5], self::KEY)->assertStatus(422);
        $this->assertDatabaseCount('request_receipts', 0);
        $this->postJson($url, ['amount' => 1], self::KEY)->assertOk()->assertJsonPath('balance', '1.00');
    }

    public function test_replay_preserves_the_original_balance_and_paid_invoice_ids(): void
    {
        $id = $this->client();
        $this->order($id, 500);
        $this->artisan('invoices:generate')->assertSuccessful();
        $url = "/clients/$id/top-up";
        $first = $this->postJson($url, ['amount' => 5], self::KEY)->assertOk()
            ->assertJsonPath('balance', '0.00')->assertJsonCount(1, 'settled_invoice_ids');
        $this->postJson($url, ['amount' => 3])->assertOk();
        $retry = $this->postJson($url, ['amount' => 5], self::KEY)->assertOk();
        self::assertSame($first->getContent(), $retry->getContent());
        $this->getJson("/clients/$id")->assertJsonPath('balance', '3.00');
        $this->assertDatabaseCount('wallet_entries', 3);
    }
}
