<?php

declare(strict_types=1);

/** Only the dedicated fresh project gets this layout. Never rebuild an existing warehouse. */
function verifyLeanLayout(PDO $db): void
{
    // Pin the PL/pgSQL bodies from the migration. Verification never repairs schema drift.
    $expected = [
        'guard_order' => 'd8434d0bcb3dc1a2835897e1c229163d10882d41d9a5c3c6be82045c0f709cdc',
        'guard_invoice' => '635ea03efe202e095188a5e8773a2c4631e5e0bbd8f183347ac5025b27200b28',
        'reject_edit' => '64bd3ba42674ca450f05c3814d62382aa6fc2a5d916f35e98d1ef40519c03cd0',
        'remember_arrivals' => 'fa29f7300b7d18bf51c960495d176065078ec653aa2b444c097d4f951ce4fb84',
        'protect_line_index' => 'ef0984c2c8c585841a44c8b16cd55aa126bf6d198f80a8075740ce8eb3432ff0',
        'reset_line_index' => '809fafb5e7a63fadc2ba9ebbae168cf246d4ffae0086346a0619077ac5a7e43b',
        'guard_invoice_links' => 'c13b2545906ff29dc18aa8829d973f7412e5c5271951223f2d9269439e066d2a',
        'require_invoice_orders' => '47355a2aff1fe7e055a6f8a103485e87f97da828674fd93526440241656aadbe',
    ];
    $inspect = <<<'SQL'
        SELECT p.proname, replace(p.prosrc, chr(13), '')
        FROM pg_proc p JOIN pg_language l ON p.prolang=l.oid
        WHERE p.pronamespace='public'::regnamespace AND p.pronargs=0
          AND p.proname IN ('guard_order','guard_invoice','reject_edit','guard_invoice_links',
                            'require_invoice_orders','remember_arrivals','protect_line_index','reset_line_index')
          AND l.lanname='plpgsql' AND p.prorettype='trigger'::regtype
          AND NOT p.prosecdef AND p.proconfig IS NULL AND p.provolatile='v'
        SQL;

    $db->beginTransaction();
    try {
        $db->exec('SET LOCAL search_path = pg_catalog, public');
        $db->exec('LOCK TABLE public.clients, public.invoices, public.orders, public.arrival_hints,
                   public.invoice_lines, public.wallet_entries, public.request_receipts IN SHARE ROW EXCLUSIVE MODE');
        // Compare declarative PostgreSQL 17 definitions. A disabled trigger,
        // changed transition table, missing primary key or unique hint index
        // changes concurrency or correctness and must prevent startup.
        $compatible = $db->query(<<<'SQL'
            WITH expected_triggers(def) AS (VALUES
                ('CREATE TRIGGER check_inserted_links AFTER INSERT ON public.orders REFERENCING NEW TABLE AS changed_orders FOR EACH STATEMENT EXECUTE FUNCTION guard_invoice_links()'),
                ('CREATE TRIGGER check_updated_links AFTER UPDATE ON public.orders REFERENCING NEW TABLE AS changed_orders FOR EACH STATEMENT EXECUTE FUNCTION guard_invoice_links()'),
                ('CREATE TRIGGER hint_insert AFTER INSERT ON public.orders REFERENCING NEW TABLE AS changed_orders FOR EACH STATEMENT EXECUTE FUNCTION remember_arrivals()'),
                ('CREATE TRIGGER hint_update AFTER UPDATE ON public.orders REFERENCING NEW TABLE AS changed_orders FOR EACH STATEMENT EXECUTE FUNCTION remember_arrivals()'),
                ('CREATE TRIGGER hint_truncate AFTER TRUNCATE ON public.orders FOR EACH STATEMENT EXECUTE FUNCTION remember_arrivals()'),
                ('CREATE TRIGGER reset_lines AFTER TRUNCATE ON public.orders FOR EACH STATEMENT EXECUTE FUNCTION reset_line_index()'),
                ('CREATE TRIGGER reset_projection AFTER TRUNCATE ON public.invoice_lines FOR EACH STATEMENT EXECUTE FUNCTION reset_line_index()'),
                ('CREATE TRIGGER immutable_lines BEFORE DELETE OR UPDATE ON public.invoice_lines FOR EACH ROW EXECUTE FUNCTION reject_edit()'),
                ('CREATE TRIGGER protect_lines BEFORE INSERT ON public.invoice_lines FOR EACH STATEMENT EXECUTE FUNCTION protect_line_index()'),
                ('CREATE TRIGGER preserve_billed_order AFTER DELETE OR UPDATE ON public.orders FOR EACH ROW WHEN ((old.invoice_id IS NOT NULL)) EXECUTE FUNCTION guard_order()'),
                ('CREATE TRIGGER preserve_invoice BEFORE DELETE OR UPDATE ON public.invoices FOR EACH ROW EXECUTE FUNCTION guard_invoice()'),
                ('CREATE CONSTRAINT TRIGGER require_invoice_orders AFTER INSERT ON public.invoices DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION require_invoice_orders()'),
                ('CREATE TRIGGER immutable_receipt BEFORE DELETE OR UPDATE ON public.request_receipts FOR EACH ROW EXECUTE FUNCTION reject_edit()'),
                ('CREATE TRIGGER immutable_wallet BEFORE DELETE OR UPDATE ON public.wallet_entries FOR EACH ROW EXECUTE FUNCTION reject_edit()')
            ), installed AS (
                SELECT pg_get_triggerdef(oid) AS def, tgenabled FROM pg_trigger
                WHERE NOT tgisinternal AND tgrelid IN (
                    'orders'::regclass, 'invoices'::regclass, 'invoice_lines'::regclass,
                    'arrival_hints'::regclass, 'request_receipts'::regclass, 'wallet_entries'::regclass
                )
            )
            SELECT NOT EXISTS (
                SELECT FROM expected_triggers e FULL JOIN installed i USING (def)
                WHERE e.def IS NULL OR i.tgenabled IS DISTINCT FROM 'O'
            ) AND EXISTS (
                SELECT FROM pg_class WHERE oid='clients'::regclass AND reloptions @> ARRAY['fillfactor=48']
            ) AND EXISTS (
                SELECT FROM pg_class WHERE oid='orders'::regclass AND reloptions @> ARRAY['fillfactor=47']
            ) AND 4=(
                SELECT count(*) FROM pg_class WHERE oid IN ('arrival_hints'::regclass, 'invoice_lines'::regclass,
                        'orders'::regclass, 'invoices'::regclass)
                  AND relkind='r' AND relpersistence='p' AND NOT relrowsecurity
            ) AND 13=(
                SELECT count(*) FROM pg_attribute WHERE attnotnull AND NOT attisdropped AND (
                    (attrelid='arrival_hints'::regclass AND attname IN ('client_id','first_id','last_id') AND atttypid='bigint'::regtype)
                    OR (attrelid='invoice_lines'::regclass AND attname IN ('client_id','invoice_id') AND atttypid='bigint'::regtype)
                    OR (attrelid='invoice_lines'::regclass AND attname='order_ids' AND atttypid='bigint[]'::regtype)
                    OR (attrelid='orders'::regclass AND attname IN ('id','client_id','amount_cents') AND atttypid='bigint'::regtype)
                    OR (attrelid='orders'::regclass AND attname='status' AND atttypid='text'::regtype)
                    OR (attrelid='invoices'::regclass AND attname IN ('id','client_id','total_cents') AND atttypid='bigint'::regtype)
                )
            ) AND (
                SELECT count(*)=4 AND bool_and(indisvalid AND indisready AND indislive AND pg_get_indexdef(indexrelid) IN (
                    'CREATE UNIQUE INDEX orders_pkey ON public.orders USING btree (id)',
                    'CREATE INDEX orders_by_owner ON public.orders USING btree (client_id, id)',
                    'CREATE INDEX arrival_hints_client ON public.arrival_hints USING btree (client_id)',
                    'CREATE UNIQUE INDEX invoice_lines_pkey ON public.invoice_lines USING btree (invoice_id)'
                )) AND count(*) FILTER (WHERE indisprimary AND indimmediate)=2
                FROM pg_index WHERE indrelid IN ('orders'::regclass, 'arrival_hints'::regclass, 'invoice_lines'::regclass)
            ) AND EXISTS (
                SELECT FROM pg_constraint WHERE conrelid='invoice_lines'::regclass AND contype='c' AND convalidated
                    AND pg_get_constraintdef(oid)='CHECK ((cardinality(order_ids) > 0))'
            ) AND (
                -- Four wallet references and two composite invoice references.
                -- Match each exactly once, including all native FK triggers.
                SELECT count(*)=6 AND count(DISTINCT (c.conrelid,c.confrelid))=6 AND bool_and(
                    c.convalidated AND NOT c.condeferrable
                    AND 4=(SELECT count(*) FROM pg_trigger t WHERE t.tgconstraint=c.oid
                           AND t.tgisinternal AND t.tgenabled='O')
                    AND ((c.conrelid IN ('invoices'::regclass, 'orders'::regclass, 'wallet_entries'::regclass, 'request_receipts'::regclass)
                          AND pg_get_constraintdef(c.oid)='FOREIGN KEY (client_id) REFERENCES clients(id)')
                      OR (c.conrelid IN ('invoice_lines'::regclass, 'wallet_entries'::regclass)
                          AND pg_get_constraintdef(c.oid)='FOREIGN KEY (client_id, invoice_id) REFERENCES invoices(client_id, id)'))
                )
                FROM pg_constraint c
                WHERE c.contype='f' AND c.conrelid IN ('invoices'::regclass, 'orders'::regclass,
                        'wallet_entries'::regclass, 'request_receipts'::regclass, 'invoice_lines'::regclass)
            )
            SQL)->fetchColumn();
        if (! $compatible) {
            throw new RuntimeException('Unexpected invoice guard or order triggers.');
        }

        $installed = $db->query($inspect)->fetchAll(PDO::FETCH_KEY_PAIR);
        if (array_map(static fn ($body) => hash('sha256', $body), $installed) != $expected) {
            throw new RuntimeException('Unexpected invoice guard definitions.');
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

/**
 * The reconciliation query puts derived-state failures before the 50-row limit.
 * Keep independent ledger errors visible without blocking every other wallet.
 */
function verifyLeanRecords(PDO $db): array
{
    $issues = $db->query(file_get_contents(__DIR__.'/../database/reconcile.sql'))->fetchAll(PDO::FETCH_ASSOC);
    foreach ($issues as $row) {
        if (in_array($row['violation'], ['arrival hint', 'invoice lines'], true)) {
            throw new RuntimeException('Derived billing records disagree with orders.');
        }
    }

    return $issues;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    if (PHP_SAPI !== 'cli' || getenv('APP_ENV') !== 'local' || getenv('DB_HOST') !== 'db' || getenv('DB_DATABASE') !== 'warehouse') {
        throw new RuntimeException('Expected the local warehouse service.');
    }
    $db = new PDO('pgsql:host=db;dbname=warehouse', 'warehouse', getenv('DB_PASSWORD'));
    if (($argv[1] ?? null) === '--reconcile') {
        $issues = verifyLeanRecords($db);
        if ($issues) {
            fwrite(STDERR, 'WARNING: inconsistent ledger records '.json_encode($issues, JSON_THROW_ON_ERROR).PHP_EOL);
        }
        exit;
    }
    verifyLeanLayout($db);
    if (! $db->query("SELECT 1 FROM seed_markers WHERE name='demo-v1'")->fetchColumn()
        && $db->query('SELECT EXISTS (SELECT FROM clients)')->fetchColumn()) {
        throw new RuntimeException('Refusing to seed a populated database without a demo marker.');
    }
    // Keep host file permissions out of PostgreSQL initialization. Only local setup creates this database.
    if (! $db->query("SELECT 1 FROM pg_database WHERE datname = 'warehouse_test'")->fetchColumn()) {
        $db->exec('CREATE DATABASE warehouse_test OWNER warehouse');
    }
}
