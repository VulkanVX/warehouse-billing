# Operations

## Commands

| Command | Use |
|---|---|
| `invoices:generate` | Bill everything that is ready now. Safe to repeat. Add `--json` for a machine-readable summary. |
| `invoices:generate --if-due` | What the scheduler runs. Does nothing unless the latest Monday run is missing or unfinished. |
| `billing:reconcile` | Check balances, history, invoice totals and payments. Changes nothing. |

The summary has `clients`, `issued`, `paid`, `open`, `failed` and `collected`. A failed client gives a nonzero exit code and a log line with its ID. The other clients' work is kept.

If the whole run stops, for example because the database is gone, the output is `{"complete":false,"code":"billing_interrupted"}`. Earlier groups may have committed, even within the current scan page. The scheduler tries again within five minutes. A retry reports only its own collections.

## HTTP workers and PostgreSQL

The regular Compose app handles one request at a time per PHP process. Each process can retain one PostgreSQL connection for the fixed warehouse database. Budget database slots for the serving processes, including the parent that can also accept traffic, plus CLI, scheduler and administrative work. Five idle HTTP sessions were observed with `PHP_CLI_SERVER_WORKERS=4`.

On each checkout [the HTTP connector](../app/Http/HttpPostgresConnector.php) rolls back any leftover transaction and runs `DISCARD ALL` outside a transaction. Laravel then reapplies its connection settings. A failed reset stops that request before any wallet mutation. No application objects, balances, receipts or transaction results are cached between requests. Every payment still locks the client and commits separately. A database outage during a write can still leave the client unsure of the outcome. Retry with the original idempotency key.

The binding lives in [the shared HTTP bootstrap](../bootstrap/http.php) and requires both the built-in server and the reuse switch. The regular Compose API and the live weekly demonstration enable it. CLI billing, migrations, tests and the small multi-session playground use their own connections. Keep this optimization limited to sequential workers with a single fixed database. Disable it for multiplexed runtimes, external pooling, session-dependent extensions or a tight connection budget. In a POSIX shell, run `BILLING_REUSE_DB=0 docker compose up -d --no-deps --force-recreate app` on an existing stack. Recreate the app with the variable unset to restore the default. Drain active traffic before replacing workers.

[Server startup](../docker/serve.sh) builds a private Laravel configuration snapshot inside the container after setup creates the key. It contains credentials. Keep it out of source, images, logs and support bundles. Recreate the app after changing environment variables or rotating credentials. The cache path is exported only to the server so a separate Artisan command still selects its own database. [Weekly benchmark and trade-offs](weekly-benchmark.md)

## How the weekly run recovers

`billing_runs` holds one row per Monday.

- **No row** means the next check scans the eligible population again. An interruption can leave committed groups. Existing order links and payments prevent rebilling those clients for the same orders.
- **A list of client IDs** means only these clients are retried for this week. Their new arrivals can be included. New arrivals for other clients wait for the next scan.
- **An empty list** closes the week.

The due time comes from one reading of the Vilnius clock. Just before Monday 08:00 the previous Monday is due. At 08:00 the new week is due. This is a scheduling boundary, not a financial period cutoff. After multiple missed weeks a single scan bills eligible work for the latest due Monday. Each statement sees committed arrivals at its own snapshot. There is no arrival-time column from which to reconstruct historical invoices.

A PostgreSQL session advisory lock coordinates scheduled checks. PostgreSQL releases it if the connection dies. Laravel can reconnect between transactions, so the final checkpoint verifies the original connection inside a short transaction. A replacement connection cannot mark the week complete. This guard relies on a stable PostgreSQL session. Do not put this job behind transaction-mode pooling. A fresh installation starts with the latest due week closed. Manual billing ignores the weekly marker and does not advance it.

## Architecture

- `app/Http` validates requests. `app/Accounts` handles top-ups, charges, stored replies and client history.
- `ClientTransaction` locks client rows in ID order. `WalletWriter` saves each balance change with its journal entry.
- `CandidateClients` finds clients with work, 500 at a time. A client with no new arrivals and an unaffordable oldest invoice is only counted.
- `InvoiceBatch` groups eligible IDs after filtering out clients that only need their open invoices counted. `WeeklyRun` passes a 100-wallet transaction limit, including retries of pending clients and the deferred lock pass. The direct `invoices:generate` command without `--if-due` retains 500. A known record failure falls back to individual clients in the affected group. A systemic failure interrupts the job.
- `IssueInvoice` adds up and links the same locked orders. `SettleOpenInvoices` pays the oldest affordable invoices.
- `database/warehouse.sql` holds the tables, constraints and triggers.

## Consistency and recovery

The service uses PostgreSQL's default READ COMMITTED isolation. A payment first locks its client with FOR NO KEY UPDATE. After a wait, the next statement sees the preceding commit, including a receipt saved under the same key. Separate clients can progress concurrently. Billing acquires wallet locks in ascending order, skips busy wallets on the first pass and revisits them after the ready groups commit. If billing locks a wallet first, an incoming payment waits for that transaction to finish. An order lock conflict aborts the affected group to prevent missing invoice lines.

The key belongs to a client across both write routes. Amounts compare in cents. A receipt carries the original body and status for a successful write or business decline. A new intent needs a new key. A timeout, 503 or interrupted connection can leave the outcome unknown. Retry a keyed intent unchanged. Without a key, reconcile against the originating system and wallet history before taking another payment. Only serialization failures and deadlocks trigger automatic transaction retries, up to three attempts. An unknown statement outcome (40003) interrupts billing and maps to HTTP 503 on a payment.

Invoice creation and payment are atomic within each transaction group. The weekly limit counts clients, so all of one client's orders and settlements stay together. The weekly advisory lock spans every group and the checkpoint still follows the complete pass. A billing summary describes that invocation, including any clients it skipped. It is not a snapshot of all wallets under concurrent traffic. Reconcile after an interruption. Reconciliation detects discrepancies but does not repair them. The journal and constraints do not replace restricted database roles, monitored backups or tested restores.

## Next steps for production

Prioritize caller authentication, client authorization, least-privilege database roles and a durable backup and restore plan. Alert on repeatedly pending clients, scheduler lag, reconciliation failures and payment latency. Size the connection pool and tune page size only after measuring representative contention. Agree receipt retention with the caller's retry horizon. [Integration options](integrations.md) describe the separate decisions needed for external systems.

## Warehouse writes

Adding new orders needs no special care.

To change existing orders, use one transaction and lock the affected `clients` rows first with `SELECT … ORDER BY id FOR UPDATE`. In PHP, `ClientTransaction::run` does this for one client. If a writer skips this step, billing postpones that client instead of dropping an order from the invoice.

To import an existing unpaid invoice, insert it and attach **all** its orders in one statement before committing. PostgreSQL rejects a wrong total or an invoice with no orders. See `tests/Feature/InvoiceLinksTest.php`.

## Lifecycle

- `docker compose down` stops the service and keeps the data.
- `docker compose up --build` rebuilds after a code change.
- `docker compose logs setup app scheduler` shows startup, errors and billing results. Match a server error by its `request_id`.
- `docker compose down -v` **deletes all data**. Use it to reset the demo.

`sh scripts/ci.sh` runs the service and demo smoke tests in separate temporary projects. It needs a POSIX shell. The GitHub Actions workflow runs the same script.

The app uses PHP's built-in web server and demo credentials, and listens only on this computer. Use a real web server and backups in production.
