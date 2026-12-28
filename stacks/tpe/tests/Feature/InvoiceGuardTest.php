<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

final class InvoiceGuardTest extends TestCase
{
    public function test_startup_rejects_storage_and_invoice_constraint_drift_without_repairing_it(): void
    {
        $db = DB::connection()->getPdo();
        $fk = 'invoice_lines_client_id_invoice_id_fkey';
        $definition = "ADD CONSTRAINT $fk FOREIGN KEY (client_id, invoice_id) REFERENCES invoices (client_id, id)";
        foreach ([
            ['ALTER TABLE clients SET (fillfactor=100)', 'ALTER TABLE clients SET (fillfactor=48)'],
            ['ALTER TABLE orders SET (fillfactor=100)', 'ALTER TABLE orders SET (fillfactor=47)'],
            ['ALTER TABLE orders ALTER COLUMN client_id DROP NOT NULL', 'ALTER TABLE orders ALTER COLUMN client_id SET NOT NULL'],
            ['ALTER TABLE orders ALTER COLUMN amount_cents DROP NOT NULL', 'ALTER TABLE orders ALTER COLUMN amount_cents SET NOT NULL'],
            ['ALTER TABLE orders ENABLE ROW LEVEL SECURITY', 'ALTER TABLE orders DISABLE ROW LEVEL SECURITY'],
            ['ALTER INDEX orders_by_owner RENAME TO wrong_index', 'ALTER INDEX wrong_index RENAME TO orders_by_owner'],
            ['CREATE INDEX extra_invoice_index ON orders (invoice_id)', 'DROP INDEX extra_invoice_index'],
            ['ALTER TABLE invoices DISABLE TRIGGER require_invoice_orders', 'ALTER TABLE invoices ENABLE TRIGGER require_invoice_orders'],
            ['ALTER TABLE orders DISABLE TRIGGER hint_update', 'ALTER TABLE orders ENABLE TRIGGER hint_update'],
            ['ALTER TABLE orders DISABLE TRIGGER reset_lines', 'ALTER TABLE orders ENABLE TRIGGER reset_lines'],
            ['ALTER TABLE orders DISABLE TRIGGER check_inserted_links', 'ALTER TABLE orders ENABLE TRIGGER check_inserted_links'],
            ['ALTER TABLE invoice_lines DISABLE TRIGGER reset_projection', 'ALTER TABLE invoice_lines ENABLE TRIGGER reset_projection'],
            ['ALTER INDEX arrival_hints_client RENAME TO wrong_hints', 'ALTER INDEX wrong_hints RENAME TO arrival_hints_client'],
            ['ALTER TABLE arrival_hints ALTER COLUMN first_id DROP NOT NULL', 'ALTER TABLE arrival_hints ALTER COLUMN first_id SET NOT NULL'],
            ['ALTER TABLE invoice_lines DISABLE TRIGGER immutable_lines', 'ALTER TABLE invoice_lines ENABLE TRIGGER immutable_lines'],
            ['ALTER TABLE invoice_lines DISABLE TRIGGER protect_lines', 'ALTER TABLE invoice_lines ENABLE TRIGGER protect_lines'],
            ['ALTER TABLE invoice_lines ALTER COLUMN client_id DROP NOT NULL', 'ALTER TABLE invoice_lines ALTER COLUMN client_id SET NOT NULL'],
            ['ALTER TABLE invoice_lines ALTER COLUMN order_ids DROP NOT NULL', 'ALTER TABLE invoice_lines ALTER COLUMN order_ids SET NOT NULL'],
            ["ALTER TABLE invoice_lines DROP CONSTRAINT $fk, $definition NOT VALID", "ALTER TABLE invoice_lines VALIDATE CONSTRAINT $fk"],
            ["ALTER TABLE invoice_lines ALTER CONSTRAINT $fk DEFERRABLE", "ALTER TABLE invoice_lines ALTER CONSTRAINT $fk NOT DEFERRABLE"],
            ["ALTER TABLE invoice_lines DROP CONSTRAINT $fk, ADD CONSTRAINT $fk FOREIGN KEY (invoice_id) REFERENCES invoices (id)",
                "ALTER TABLE invoice_lines DROP CONSTRAINT $fk, $definition"],
            ['ALTER TABLE orders DROP CONSTRAINT orders_client_id_fkey', 'ALTER TABLE orders ADD FOREIGN KEY (client_id) REFERENCES clients (id)'],
        ] as [$change, $restore]) {
            $db->exec($change);
            try {
                verifyLeanLayout($db);
                self::fail('Startup accepted schema drift: '.$change);
            } catch (RuntimeException $error) {
                self::assertSame('Unexpected invoice guard or order triggers.', $error->getMessage());
                self::assertFalse($db->inTransaction());
            } finally {
                $db->exec($restore);
            }
            verifyLeanLayout($db);
        }
    }

    public function test_startup_separates_wallet_drift_from_missing_arrivals_and_wrong_invoice_history(): void
    {
        $id = $this->client();
        $first = $this->order($id, 100);
        $last = $this->order($id, 200);
        $this->artisan('invoices:generate')->assertSuccessful();
        $this->order($id, 300);
        $db = DB::connection()->getPdo();
        self::assertSame([], verifyLeanRecords($db));
        DB::beginTransaction();
        try {
            // More than the reporting limit. A derived-state failure must still be visible.
            DB::statement("INSERT INTO clients (name, balance_cents) SELECT 'drift', 1 FROM generate_series(1, 60)");
            $warnings = verifyLeanRecords($db);
            self::assertCount(50, $warnings);
            self::assertSame(['balance'], array_unique(array_column($warnings, 'violation')));
            foreach ([
                'DELETE FROM arrival_hints',
                "UPDATE arrival_hints SET last_id = $last",
                // A stale invoice ID can have neither a header nor a projection.
                // A changed owner alone leaves the original amount and IDs intact.
                "ALTER TABLE orders DISABLE TRIGGER check_inserted_links;
                 INSERT INTO orders (client_id, amount_cents, status, invoice_id) VALUES ($id, 1, 'arrived', -100)",
                "ALTER TABLE orders DISABLE TRIGGER preserve_billed_order;
                 ALTER TABLE orders DISABLE TRIGGER check_updated_links;
                 UPDATE orders SET client_id=(SELECT max(id) FROM clients) WHERE id=$first",
                'ALTER TABLE invoice_lines DISABLE TRIGGER immutable_lines;
                 ALTER TABLE invoice_lines DROP CONSTRAINT invoice_lines_client_id_invoice_id_fkey;
                 UPDATE invoice_lines SET client_id = -1',
                "ALTER TABLE invoice_lines DISABLE TRIGGER immutable_lines;
                 UPDATE invoice_lines SET order_ids = ARRAY[$last, $first]::bigint[];
                 ALTER TABLE invoice_lines ENABLE TRIGGER immutable_lines",
                'ALTER TABLE invoice_lines DISABLE TRIGGER immutable_lines;
                 DELETE FROM invoice_lines;
                 ALTER TABLE invoice_lines ENABLE TRIGGER immutable_lines',
            ] as $damage) {
                DB::beginTransaction();
                try {
                    DB::unprepared($damage);
                    verifyLeanRecords($db);
                    self::fail('Startup accepted inaccurate derived records.');
                } catch (RuntimeException $error) {
                    self::assertSame('Derived billing records disagree with orders.', $error->getMessage());
                } finally {
                    DB::rollBack();
                }
            }
        } finally {
            DB::rollBack();
        }
        self::assertSame([], verifyLeanRecords($db));
    }

    public function test_validation_is_repeatable_but_refuses_a_disabled_trigger(): void
    {
        $db = DB::connection()->getPdo();
        verifyLeanLayout($db);
        $db->exec('ALTER TABLE orders DISABLE TRIGGER check_updated_links');
        try {
            verifyLeanLayout($db);
            self::fail('Startup accepted a disabled invoice check.');
        } catch (RuntimeException $error) {
            self::assertSame('Unexpected invoice guard or order triggers.', $error->getMessage());
            self::assertFalse($db->inTransaction());
        } finally {
            $db->exec('ALTER TABLE orders ENABLE TRIGGER check_updated_links');
        }
        verifyLeanLayout($db);
    }

    public function test_scheduled_guard_checks_prior_links_and_rejects_late_changes(): void
    {
        foreach ([0, 100] as $balance) {
            $client = $this->client($balance);
            $this->order($client, 100);
            $extra = $this->order($client, 100, 'problem');
            $this->artisan('invoices:generate')->assertSuccessful();
            $invoice = DB::table('invoices')->where('client_id', $client)->sole();
            try {
                DB::transaction(function () use ($invoice, $extra) {
                    DB::statement("SET LOCAL tpe.guard_keys = 'on'");
                    DB::table('orders')->where('id', $extra)->update([
                        'status' => 'arrived', 'invoice_id' => $invoice->id,
                    ]);
                });
                self::fail('The total included only the newly attached order.');
            } catch (QueryException $error) {
                self::assertSame('23514', (string) $error->getCode());
            }
            $this->assertDatabaseHas('orders', ['id' => $extra, 'status' => 'problem', 'invoice_id' => null]);
        }
    }

    public function test_only_the_persistent_journal_can_authorize_invoice_payment(): void
    {
        $client = $this->client();
        $this->order($client, 100);
        $this->artisan('invoices:generate')->assertSuccessful();
        $invoice = DB::table('invoices')->sole()->id;
        try {
            DB::transaction(function () use ($client, $invoice) {
                DB::statement('CREATE TEMP TABLE wallet_entries (
                    client_id bigint, invoice_id bigint, delta_cents bigint
                ) ON COMMIT DROP');
                DB::insert('INSERT INTO pg_temp.wallet_entries VALUES (?, ?, -100)', [$client, $invoice]);
                DB::update('UPDATE invoices SET paid_at=clock_timestamp() WHERE id=?', [$invoice]);
                self::fail('A temporary journal entry authorized payment.');
            });
        } catch (QueryException $error) {
            self::assertSame('23514', (string) $error->getCode());
        }
        $this->assertDatabaseHas('invoices', ['id' => $invoice, 'paid_at' => null]);
        $this->assertDatabaseCount('wallet_entries', 0);
    }
}
