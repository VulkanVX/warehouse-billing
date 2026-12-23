<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Shared\ClientTransaction;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class InvoiceLinksTest extends TestCase
{
    public function test_neither_open_nor_paid_invoices_can_gain_extra_orders(): void
    {
        foreach ([0, 3500] as $opening) {
            $id = $this->client($opening);
            $this->order($id, 3500);
            $late = $this->order($id, 5000, 'problem');
            $this->artisan('invoices:generate')->assertSuccessful();
            $invoice = DB::table('invoices')->where('client_id', $id)->sole();
            self::assertSame($opening > 0, $invoice->paid_at !== null);

            foreach ([
                "INSERT INTO orders (client_id, amount_cents, status, invoice_id)
                    VALUES ($id, 5000, 'arrived', $invoice->id)",
                "UPDATE orders SET status = 'arrived', invoice_id = $invoice->id WHERE id = $late",
            ] as $statement) {
                try {
                    DB::statement($statement);
                    self::fail('An extra order was attached to an issued invoice.');
                } catch (QueryException $error) {
                    self::assertSame('23514', (string) $error->getCode());
                }
            }

            self::assertSame(1, DB::table('orders')->where('invoice_id', $invoice->id)->count());
            $this->assertDatabaseHas('orders', ['id' => $late, 'status' => 'problem', 'invoice_id' => null]);
        }
    }

    public function test_an_incomplete_import_cannot_leave_a_payable_invoice(): void
    {
        $id = $this->client();
        try {
            DB::table('invoices')->insert(['client_id' => $id, 'total_cents' => 3500]);
            self::fail('An invoice with no orders was committed.');
        } catch (QueryException $error) {
            self::assertSame('23514', (string) $error->getCode());
        }

        $this->assertDatabaseCount('invoices', 0);
        $this->postJson("/clients/$id/top-up", ['amount' => 35])->assertOk()
            ->assertJsonPath('balance', '35.00')->assertJsonPath('settled_invoice_ids', []);
    }

    public function test_import_commits_the_complete_invoice_and_orders_together(): void
    {
        $id = $this->client();
        $invoice = app(ClientTransaction::class)->run($id, function () use ($id): int {
            $invoice = DB::table('invoices')->insertGetId(['client_id' => $id, 'total_cents' => 3500]);
            DB::statement("INSERT INTO orders (client_id, amount_cents, status, invoice_id)
                VALUES (?, 2000, 'arrived', ?), (?, 1500, 'arrived', ?)", [$id, $invoice, $id, $invoice]);

            return $invoice;
        });
        $this->postJson("/clients/$id/top-up", ['amount' => 35])->assertOk()
            ->assertJsonPath('settled_invoice_ids', [$invoice]);
    }
}
