<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class ClientApiTest extends TestCase
{
    // Bypass postJson() to preserve trailing decimals, duplicate names and malformed JSON.
    private function sendBody(string $path, string $body): TestResponse
    {
        return $this->call('POST', $path, [], [], [], ['CONTENT_TYPE' => 'application/json'], $body);
    }

    public static function invalidBodies(): iterable
    {
        foreach (['0', '"0.00"', '-1', '"-0.01"', 'false', 'null', '[]', '{}', '0.001', '1.230',
            '"1.999"', '"1,50"', '"€2"', '" 3 "', '"+3"', '".5"', '"1e2"', '1e2',
            '92233720368547758.08', '"92233720368547758.08"'] as $value) {
            yield "amount $value" => ['{"amount":'.$value.'}', 422];
        }
        foreach (['{}', 'null', '33', '[]', '{"amount":2,"client_id":9}', '{"amount":1,"currency":"EUR"}'] as $body) {
            yield "shape $body" => [$body, 422];
        }
        foreach (['', '{"amount":', '{"amount":NaN}', '{"amount":Infinity}', '{"amount":1,"amount":2}',
            '{"amount":1,"\\u0061mount":2}'] as $body) {
            yield "invalid JSON $body" => [$body, 400];
        }
    }

    #[DataProvider('invalidBodies')]
    public function test_both_writes_reject_invalid_bodies_without_mutating_the_wallet(string $body, int $status): void
    {
        $id = $this->client(1000);
        foreach (['charge', 'top-up'] as $action) {
            $this->sendBody("/clients/$id/$action", $body)
                ->assertStatus($status)->assertJsonPath('status', $status)
                ->assertJsonStructure(['type', 'title', 'code']);
        }
        $this->assertDatabaseHas('clients', ['id' => $id, 'balance_cents' => 1000]);
        $this->assertDatabaseCount('wallet_entries', 1);
    }

    public function test_body_limit_and_media_type(): void
    {
        $url = '/clients/'.$this->client().'/top-up';
        $this->post($url, ['amount' => 1])->assertStatus(415);
        $body = str_pad('{"amount":1}', 8192);
        $this->sendBody($url, $body)->assertOk();
        $this->sendBody($url, $body.' ')->assertStatus(413);
        $this->assertDatabaseCount('wallet_entries', 1);
    }

    public function test_unknown_clients_routes_and_methods(): void
    {
        foreach (['abc', '-1', '0', '9223372036854775808', '404'] as $id) {
            $this->getJson("/clients/$id")->assertNotFound();
            $this->postJson("/clients/$id/charge", ['amount' => 1])->assertNotFound();
            $this->postJson("/clients/$id/top-up", ['amount' => 1])->assertNotFound();
        }
        $this->getJson('/orders')->assertNotFound();
        $this->getJson('/clients/1/top-up')->assertStatus(405)->assertHeader('Allow');
        $this->putJson('/clients/1')->assertStatus(405)->assertHeader('Allow');
    }

    public function test_only_the_actual_http_verb_controls_routing(): void
    {
        $url = '/clients/'.$this->client();
        $this->postJson($url, ['_method' => 'GET'])->assertStatus(405);
        $this->postJson($url, [], ['X-HTTP-Method-Override' => 'GET'])->assertStatus(405);
        $this->postJson("$url/top-up", ['amount' => 1, '_method' => 'PUT'])->assertStatus(422);
        $this->assertDatabaseCount('wallet_entries', 0);
    }

    public function test_charges_credits_and_exact_shortfalls(): void
    {
        $id = $this->client(1210);
        $url = "/clients/$id";
        $this->postJson("$url/top-up", ['amount' => '7.90'])->assertOk()
            ->assertJson(['client_id' => $id, 'currency' => 'EUR', 'balance' => '20.00', 'settled_invoice_ids' => []]);
        $this->postJson("$url/charge", ['amount' => 2.35])->assertOk()->assertJsonPath('balance', '17.65');
        $error = $this->postJson("$url/charge", ['amount' => '17.66'])->assertStatus(409)
            ->assertJson(['code' => 'insufficient_funds', 'balance' => '17.65', 'requested' => '17.66', 'shortfall' => '0.01']);
        self::assertStringStartsWith('application/problem+json', $error->headers->get('Content-Type'));
        $this->postJson("$url/charge", ['amount' => '17.65'])->assertOk()->assertJsonPath('balance', '0.00');
        $this->getJson($url)->assertOk()->assertJsonPath('balance', '0.00')->assertJsonPath('invoices', []);
        self::assertSame([1210, 790, -235, -1765], DB::table('wallet_entries')->orderBy('id')->pluck('delta_cents')->all());
    }

    public function test_repeated_single_cent_operations_preserve_exact_totals(): void
    {
        $url = '/clients/'.$this->client();
        for ($i = 0; $i < 100; $i++) {
            $this->sendBody("$url/top-up", '{"amount":0.01}')->assertOk();
        }
        $this->postJson("$url/charge", ['amount' => 1])->assertOk()->assertJsonPath('balance', '0.00');
        $this->assertDatabaseCount('wallet_entries', 101);
    }

    public function test_bigint_input_and_result_boundaries_are_distinct(): void
    {
        $url = '/clients/'.$this->client();
        $this->sendBody("$url/top-up", '{"amount":92233720368547758.07}')->assertOk()
            ->assertJsonPath('balance', '92233720368547758.07');
        $this->postJson("$url/top-up", ['amount' => '0.01'])->assertStatus(409)->assertJsonPath('code', 'balance_limit');
        $this->postJson("$url/charge", ['amount' => '92233720368547758.07'])->assertOk()->assertJsonPath('balance', '0.00');
        $this->assertDatabaseCount('wallet_entries', 2);
    }
}
