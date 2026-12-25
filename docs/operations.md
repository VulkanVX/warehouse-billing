# Operations

[API examples](#api-examples) · [Billing commands](#commands) · [Recovery](#when-something-goes-wrong) · [Architecture](#architecture) · [Service lifecycle](#lifecycle) · [Decision guide](decisions.md)

## API examples

Run `docker compose up` in the folder containing [compose.yaml](../compose.yaml). Leave it open and use a second terminal in the same folder for these commands. The `setup` container creates tables, seeds the sample customers and exits with code 0. A seed marker keeps later starts from duplicating the fixtures. The API listens at [127.0.0.1:8000](http://127.0.0.1:8000/clients/1). To use another port, set `BILLING_PORT` before starting and change the URLs below.

The [Traditional](http://127.0.0.1:8090/) and [TPE](http://127.0.0.1:8090/tpe/) demos run on separate networks with their own PostgreSQL instances. The following requests affect only the persistent regular database. A demo reset leaves those records intact.

On fresh data, `docker compose exec app php artisan invoices:generate --json` issues three invoices. Two are paid for €47 in total. Running it again before any further changes collects €0.

| Client | Starting balance | Sample orders | After the first run |
|---|---:|---|---|
| 1 · Austėja | €100 | Arrived €20 and €15, problem €50 | €35 paid, €65 left |
| 2 · Mantas | €50 | Arrived €80 | €80 open, €50 left |
| 3 · Ieva | €0 | Ordered €12, problem €8 | No invoice |
| 4 · Jonas | €12 | Arrived €12 | €12 paid, €0 left |

Use either set of requests below. Both use the same payment keys, so a second pass retrieves the saved replies. Use a fresh key for a new payment.

### POSIX shell

```sh
curl -sS http://127.0.0.1:8000/clients/2
curl -sS http://127.0.0.1:8000/clients/2/top-up \
  -H 'Content-Type: application/json' -H 'Idempotency-Key: mantas-30' -d '{"amount": 30}'
curl -sS http://127.0.0.1:8000/clients/1/charge \
  -H 'Content-Type: application/json' -H 'Idempotency-Key: austeja-525' -d '{"amount": "5.25"}'
```

### PowerShell

```powershell
curl.exe -sS http://127.0.0.1:8000/clients/2
Invoke-RestMethod http://127.0.0.1:8000/clients/2/top-up -Method Post -ContentType application/json -Headers @{'Idempotency-Key'='mantas-30'} -Body '{"amount": 30}'
Invoke-RestMethod http://127.0.0.1:8000/clients/1/charge -Method Post -ContentType application/json -Headers @{'Idempotency-Key'='austeja-525'} -Body '{"amount": "5.25"}'
```

### Expected responses

| Route | What to look for |
|---|---|
| `GET /clients/{id}` | Balance and invoices, newest first. The first read for client 2 shows an open €80 invoice. A fresh read after the top-up shows it paid. |
| `POST /clients/{id}/top-up` | Mantas's €30 plus €50 already available pays the €80 invoice. The response has `"balance":"0.00"` and one ID in `settled_invoice_ids`. |
| `POST /clients/{id}/charge` | Austėja has `"59.75"` left after the €5.25 charge. An amount above the available balance returns HTTP 409 with `insufficient_funds` and the shortfall. |

Send a positive EUR amount as a JSON number or decimal string with at most two fractional digits. Errors include a JSON `code`. Import [the OpenAPI contract](openapi.yaml) into an API client for paging, limits and error details.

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

The binding lives in [the shared HTTP bootstrap](../bootstrap/http.php) and requires both the built-in server and the reuse switch. The regular Compose API and the Traditional weekly demonstration enable it. The [resident TPE worker](resident.md) manages its own connection lifecycle. CLI billing, migrations and tests use their own connections. Keep this optimization limited to sequential workers with a single fixed database. Disable it for multiplexed runtimes, external pooling, session-dependent extensions or a tight connection budget. In a POSIX shell, run `BILLING_REUSE_DB=0 docker compose up -d --no-deps --force-recreate app` on an existing stack. Recreate the app with the variable unset to restore the default. Drain active traffic before replacing workers.

[Server startup](../docker/serve.sh) builds a private Laravel configuration snapshot inside the container after setup creates the key. It contains credentials. Keep it out of source, images, logs and support bundles. Recreate the app after changing environment variables or rotating credentials. The cache path is exported only to the server so a separate Artisan command still selects its own database. [Weekly benchmark and trade-offs](weekly-benchmark.md)

## When something goes wrong

| Event | Expected behavior | What to do |
|---|---|---|
| The service is down on Monday morning | The next healthy five-minute check catches up to the latest due Monday. | Check scheduler logs and the latest weekly checkpoint. |
| Billing or PostgreSQL stops halfway | Committed groups survive even partway through a scan page. An unfinished transaction rolls back. | Let the next due check pick up remaining work. For a manual run, repeat the command. Then reconcile. |
| A wallet is busy or a known data error affects a client | Billing defers busy wallets and records unresolved clients for retry. A system error can interrupt the whole run. | Investigate persistent client errors and repair damaged records through a reviewed procedure. |
| A connection drops during payment | A 503 or missing response can follow a commit. | Retry with the same client, operation, amount and key. Investigate an unkeyed write before repeating it. |
| Records disagree | The daily 03:00 Vilnius check logs inconsistencies. The service stays available. | Run `docker compose exec app php artisan billing:reconcile` and review the reported records. |

This exercise has no backup or restore service. Losing the database volume can lose the entire history.

## How the weekly run recovers

`billing_runs` holds one row per Monday.

- **No row** means the next check scans the eligible population again. An interruption can leave committed groups. Existing order links and payments prevent rebilling those clients for the same orders.
- **A list of client IDs** means only these clients are retried for this week. Their new arrivals can be included. New arrivals for other clients wait for the next scan.
- **An empty list** closes the week.

The due time comes from one reading of the Vilnius clock. Just before Monday 08:00 the previous Monday is due. At 08:00 the new week is due. This is a scheduling boundary, not a financial period cutoff. After multiple missed weeks a single scan bills eligible work for the latest due Monday. Each statement sees committed arrivals at its own snapshot. There is no arrival-time column from which to reconstruct historical invoices.

A PostgreSQL session advisory lock coordinates scheduled checks. PostgreSQL releases it if the connection dies. Laravel can reconnect between transactions, so the final checkpoint verifies the original connection inside a short transaction. A replacement connection cannot mark the week complete. This guard relies on a stable PostgreSQL session. Do not put this job behind transaction-mode pooling. A fresh installation starts with the latest due week closed. Manual billing ignores the weekly marker and does not advance it.

## Architecture

- `app/Http` validates requests. `app/Accounts` handles top-ups, charges, stored replies and client history.
- [ClientTransaction](../app/Shared/ClientTransaction.php) locks client rows in ID order. [WalletWriter](../app/Wallet/WalletWriter.php) saves each balance change with its journal entry.
- [CandidateClients](../app/Billing/CandidateClients.php) finds clients with work, 500 at a time. A client with no new arrivals and an unaffordable oldest invoice is only counted.
- [InvoiceBatch](../app/Billing/InvoiceBatch.php) groups eligible IDs after filtering out clients that only need their open invoices counted. [WeeklyRun](../app/Billing/WeeklyRun.php) passes a 100-wallet transaction limit, including retries of pending clients and the deferred lock pass. The direct `invoices:generate` command without `--if-due` retains 500. A known record failure rolls back only the affected group and retries its clients individually. Earlier commits on the same scan page survive. A systemic failure interrupts the job.
- [IssueInvoice](../app/Billing/IssueInvoice.php) adds up and links the same locked orders. [SettleOpenInvoices](../app/Billing/SettleOpenInvoices.php) pays invoices oldest first and stops at the first one the wallet cannot cover.
- [database/warehouse.sql](../database/warehouse.sql) holds the tables, constraints and triggers.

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

- `docker compose up` starts the regular API and scheduler, both live demos, the demo gateway and their PostgreSQL instances. The default launch requires Docker Compose 2.20.0 or later.
- `docker compose up app scheduler` starts only the regular service and its dependencies from a stopped project. This avoids starting the demo gateway, two controllers and four additional PostgreSQL instances.
- Press **Ctrl+C** to stop foreground services, then run `docker compose down`. The regular PostgreSQL database and application key remain in their named volumes. Use the same Compose project name and folder to reconnect to those volumes.
- `docker compose up --build` rebuilds after a code change.
- `docker compose logs setup app scheduler` shows startup, errors and billing results. Match a server error by its `request_id`.
- Each [demo-only option](demo.md#startup-options) uses a separate Compose project. Stop it with the matching Compose files before reusing port 8090.

`sh scripts/ci.sh` runs the service and demo smoke tests in separate temporary projects. It needs a POSIX shell. The GitHub Actions workflow runs the same script.

The app uses PHP's built-in web server and demo credentials, and listens only on this computer. Use a real web server and backups in production.
