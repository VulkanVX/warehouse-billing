<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

final class RequestReplayTest extends TestCase
{
    private const KEY = ['Idempotency-Key' => 'order-42'];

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
