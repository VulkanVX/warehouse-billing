<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class BatchBillingTest extends TestCase
{
    private function bill(int $exit = 0): array
    {
        self::assertSame($exit, Artisan::call('invoices:generate', ['--json' => true]));

        return json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_combined_payments_can_exceed_the_integer_limit(): void
    {
        $this->order($this->client(PHP_INT_MAX), PHP_INT_MAX);
        $this->order($this->client(PHP_INT_MAX), PHP_INT_MAX);

        $result = $this->bill();
        self::assertSame(2, $result['paid']);
        self::assertSame('184467440737095516.14', $result['collected']);
        self::assertSame([0, 0], DB::table('clients')->pluck('balance_cents')->all());
        self::assertSame('0.00', $this->bill()['collected']);
    }

    public function test_new_orders_respect_each_clients_oldest_invoice(): void
    {
        $blocked = $this->client(500);
        $funded = $this->client(600);
        $unchanged = $this->client(100);
        $this->order($blocked, 800);
        $this->order($unchanged, 200);
        self::assertSame(2, $this->bill()['open']);

        $this->order($blocked, 300);
        $this->order($funded, 100);
        $this->order($funded, 400);
        self::assertSame([
            'clients' => 3, 'issued' => 2, 'paid' => 1, 'open' => 3, 'failed' => 0, 'collected' => '5.00',
        ], $this->bill());
        self::assertSame([500, 100, 100], DB::table('clients')->orderBy('id')->pluck('balance_cents')->all());
        self::assertSame(2, DB::table('invoices')->where('client_id', $blocked)->whereNull('paid_at')->count());
    }

    public function test_one_overflow_does_not_undo_or_repeat_other_clients_payments(): void
    {
        $this->order($this->client(100), 100);
        $bad = $this->client(PHP_INT_MAX);
        $this->order($bad, PHP_INT_MAX);
        $extra = $this->order($bad, 1);
        $this->order($this->client(200), 200);

        self::assertSame([
            'clients' => 3, 'issued' => 2, 'paid' => 2, 'open' => 0, 'failed' => 1, 'collected' => '3.00',
        ], $this->bill(1));
        self::assertSame(2, DB::table('orders')->where('client_id', $bad)->whereNull('invoice_id')->count());
        $this->assertDatabaseMissing('invoices', ['client_id' => $bad]);

        DB::table('orders')->where('id', $extra)->update(['status' => 'problem']);
        self::assertSame('92233720368547758.07', $this->bill()['collected']);
        self::assertSame(3, DB::table('wallet_entries')->where('kind', 'settlement')->count());
        self::assertSame('0.00', $this->bill()['collected']);
    }

    public function test_a_rejected_debit_is_isolated_across_pages(): void
    {
        $this->fundedClientsWithOrders(2001);
        DB::unprepared(<<<'SQL'
            CREATE FUNCTION refuse_one_debit() RETURNS trigger LANGUAGE plpgsql AS
            'BEGIN RETURN NULL; END;';
            CREATE TRIGGER refuse_one_debit BEFORE UPDATE ON clients
            FOR EACH ROW WHEN (OLD.id = 777) EXECUTE FUNCTION refuse_one_debit();
            SQL);
        try {
            self::assertSame([
                'clients' => 2001, 'issued' => 2000, 'paid' => 2000, 'open' => 0,
                'failed' => 1, 'collected' => '2000.00',
            ], $this->bill(1));
            $this->assertDatabaseHas('clients', ['id' => 777, 'balance_cents' => 100]);
            $this->assertDatabaseHas('orders', ['client_id' => 777, 'invoice_id' => null]);
        } finally {
            DB::unprepared('DROP FUNCTION refuse_one_debit() CASCADE');
        }

        self::assertSame('1.00', $this->bill()['collected']);
        self::assertSame(2001, DB::table('wallet_entries')->where('kind', 'settlement')->count());
    }
}
