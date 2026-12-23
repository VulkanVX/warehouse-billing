<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class SummaryHistoryTest extends TestCase
{
    public function test_summary_skips_orders_and_preserves_history_and_cursor(): void
    {
        $id = $this->client(100);
        $first = $this->order($id, 100);
        $this->artisan('invoices:generate')->assertSuccessful();
        $second = $this->order($id, 200);
        $this->artisan('invoices:generate')->assertSuccessful();

        $url = "/clients/$id?limit=1";
        $full = $this->getJson($url)->assertOk()->assertJsonPath('invoices.0.order_ids', [$second])->json();
        self::assertIsString($full['next_cursor']);
        self::assertSame($full, $this->getJson("$url&include_orders=1")->assertOk()->json());

        DB::flushQueryLog();
        DB::enableQueryLog();
        $summary = $this->getJson("$url&include_orders=0")->assertOk()->json();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        self::assertCount(1, $queries);
        self::assertDoesNotMatchRegularExpression('/\borders\b/i', $queries[0]['query']);
        unset($full['invoices'][0]['order_ids']);
        self::assertSame($full, $summary);

        $next = $url.'&cursor='.$summary['next_cursor'];
        $this->getJson("$next&include_orders=0")->assertOk()->assertJsonPath('next_cursor', null)
            ->assertJsonPath('invoices.0.status', 'paid')->assertJsonMissingPath('invoices.0.order_ids');
        $this->getJson($next)->assertOk()->assertJsonPath('invoices.0.order_ids', [$first]);
    }

    public function test_summary_flag_accepts_only_zero_or_one_and_rejects_unknown_parameters(): void
    {
        $id = $this->client();
        foreach (['', '2', '01', 'false', '1&unknown=1'] as $value) {
            $this->getJson("/clients/$id?include_orders=$value")
                ->assertStatus(422)->assertJsonPath('code', 'invalid_page');
        }
        $this->getJson("/clients/$id?include_orders[]=1")->assertStatus(422);
    }
}
