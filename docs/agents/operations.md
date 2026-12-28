# Operations

[Start here](../../agents/README.md) · [API examples](#api-examples) · [Billing commands](#commands) · [Recovery](#when-something-goes-wrong) · [Architecture](#architecture) · [Service lifecycle](#lifecycle) · [Decision guide](decisions.md)

## API examples

Run `docker compose up` in the folder containing [compose.yaml](../../compose.yaml). Leave it open and use a second terminal in the same folder. The `setup` container migrates PostgreSQL, seeds the sample customers once and exits with code 0.

| Entry point | Where writes go |
|---|---|
| [Traditional API](http://127.0.0.1:8000/clients/1) | Persistent PostgreSQL volume. The commands below use this database. Set `BILLING_PORT` before startup to change the host port. |
| [Optional TPE API](http://127.0.0.1:8001/clients/1) | Separate persistent database. Start the [standalone TPE service](../../agents/README.md#standalone-services) to enable it. |
| [Traditional demo](http://127.0.0.1:8090/) | The gateway sends requests to a Laravel process that boots per request. Its playground and weekly workload have their own databases. |
| [TPE demo](http://127.0.0.1:8090/tpe/) | The gateway selects the optimized Laravel workers. They run the standalone TPE payment and billing code on isolated sample data. The weekly workload has separate disk-backed storage. |

All endpoints use sample data and bind to loopback. Use a trusted local machine. The API has no caller authentication. The two demo engines have independent sessions. Switching engines never transfers payments or replays a write. See [the demo guide](demo.md).

First run `docker compose exec app php artisan invoices:generate --json`. On fresh data this issues three invoices. Two are paid for €47 in total. Running it again before any further changes collects €0.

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

Send a positive EUR amount as a JSON number or decimal string with at most two fractional digits. Errors include a JSON `code`. Import [the OpenAPI contract](../openapi.yaml) into an API client for paging, limits and error details.

## Commands

Run these through `docker compose exec app php artisan`. For example, `docker compose exec app php artisan billing:reconcile` checks the sample warehouse.

| Command | Use |
|---|---|
| `invoices:generate` | Bill everything that is ready now. Safe to repeat. Add `--json` for a machine-readable summary. |
| `invoices:generate --if-due` | What the scheduler runs. Exits silently if the latest Monday is complete or another scheduled run owns the lock. A new installation marks the latest due week complete. |
| `billing:reconcile` | Check balances, history, invoice totals and payments. Changes nothing. |

The summary has `clients`, `issued`, `paid`, `open`, `failed` and `collected`. A failed client gives a nonzero exit code and a log line with its ID. The other clients' work is kept.

If the command catches a run-wide failure, `--json` reports `{"complete":false,"code":"billing_interrupted"}`. A killed process may return nothing. Earlier groups may have committed, even within the current scan page. A retry reports only its own collections.

## HTTP workers and PostgreSQL

Traditional boots Laravel for each request and can reuse a PostgreSQL connection. The optional TPE service starts five resident PHP workers. Each boots Laravel after forking and processes one request at a time. A worker can keep its own PostgreSQL connection. Allow room for five HTTP sessions, up to two concurrent billing sessions including the coordinator, and additional sessions for commands, monitoring and administration. Demo workers use separate PostgreSQL instances.

Each TPE worker clears request and scoped state after handling a response. It discards database handles on server errors and rejects a successful response if a transaction remains open. Review any new long-lived service, static cache or session-level SQL setting for state that could carry over to another customer.

The server's Laravel configuration cache contains credentials. Keep it out of logs, images and support bundles. Recreate workers after changing configuration or rotating credentials. Keep the HTTP cache private to the server process so Artisan and PHPUnit can resolve their own environments. The [test suite in the full checkout](verification.md) checks that it is connected to `warehouse_test` before resetting fixtures.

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

The due time comes from one reading of the Vilnius clock. Just before Monday 08:00 the previous Monday is due. At 08:00 the new week is due. This boundary schedules a scan. After multiple missed weeks a single scan bills eligible work for the latest due Monday. Each statement sees committed arrivals at its own snapshot. The schema has no arrival timestamp for reconstructing historical invoices.

A scheduled run starts with an exclusive PostgreSQL advisory lock. Traditional runs serially. Before TPE adds its helper, the coordinator acquires a shared lock, then releases the exclusive one. The helper also holds a shared lock. A competing scheduled check tries for the exclusive lock and exits immediately if any holder remains. The coordinator checks the original connection inside the checkpoint transaction after any helper finishes. A replacement connection cannot close the week. Use stable sessions for this job and avoid transaction-mode pooling. Manual billing ignores the weekly marker and leaves it unchanged.

## Architecture

[Project map](../../demo/index.html#architecture) · [End-to-end flow](../../demo/index.html#process) · [Full-size diagram](../system-flow.svg)

The [root launch](../../compose.yaml) combines the [Traditional service](../../stacks/traditional/) and [two isolated demos](../../compose.dual.yaml). [TPE](../../stacks/tpe/) is an independent application with its own API, scheduler, database schema and Dockerfile. Either stack can run from a copy of its folder. [Review the code diff](../../demo/index.html#engine-diff) to compare implementations.

| Responsibility | Traditional | TPE |
|---|---|---|
| Accept HTTP requests | [Per-request entry point](../../stacks/traditional/public/index.php) | [Resident PHP workers](../../stacks/tpe/runtime/worker.php) |
| Post payments and replay receipts | [AccountWrite](../../stacks/traditional/app/Accounts/AccountWrite.php) | [AccountWrite](../../stacks/tpe/app/Accounts/AccountWrite.php) |
| Lock wallets and write journal entries | [ClientTransaction](../../stacks/traditional/app/Shared/ClientTransaction.php) and [WalletWriter](../../stacks/traditional/app/Wallet/WalletWriter.php) | [ClientTransaction](../../stacks/tpe/app/Shared/ClientTransaction.php) and [WalletWriter](../../stacks/tpe/app/Wallet/WalletWriter.php) |
| Discover work and bill | [Serial billing](../../stacks/traditional/app/Billing/) | [Adaptive billing](../../stacks/tpe/app/Billing/) and [scheduling rules](decisions.md#weekly-billing) |
| Validate invoices | [Per-order references](../../stacks/traditional/database/warehouse.sql) | [Grouped ownership checks](../../stacks/tpe/database/warehouse.sql) and [startup validation](../../stacks/tpe/docker/verify-layout.php) |

Both scan up to 500 candidates at a time. Scheduled transactions cover at most 100 wallets. Manual billing runs serially with up to 500. Known record failures roll back one group and retry clients individually. A client with no new arrivals and an unaffordable oldest invoice is only counted.

On TPE, startup rejects schema drift, missing arrival coverage and invoice lists that disagree with the orders. Keep imports away from `arrival_hints` and `invoice_lines`. Deleting a hint outside billing can delay invoice discovery. Reconcile after imports. The Compose accounts have setup privileges and are unsuitable for third-party integrations.

## Consistency and recovery

At PostgreSQL `READ COMMITTED` isolation, each payment locks its client with `FOR NO KEY UPDATE`. After waiting, the following statement can see a newly committed receipt. Other wallets remain available. Billing acquires wallet locks in ascending order, skips busy wallets on the first pass and revisits them after the ready groups commit.

A key belongs to one client across both write routes. The operation and amount in cents must match. A replay returns the original body and status for a successful write or business decline. The transaction wrapper retries only serialization failures and deadlocks, up to three attempts. An unknown statement outcome (`40003`) interrupts billing and maps to HTTP 503 on a payment.

Each transaction group commits issuance and settlement together. One wallet stays within a single group, regardless of order count. The summary describes this invocation. Concurrent payments can change balances while the scan runs. Reconcile after an interruption and investigate any discrepancies manually.

## Next steps for production

Prioritize caller authentication, client authorization, least-privilege database roles and a durable backup and restore plan. Alert on repeatedly pending clients, scheduler lag, reconciliation failures and payment latency. Size the connection pool and tune page size only after measuring representative contention. Agree receipt retention with the caller's retry horizon. [Integration options](integrations.md) describe the separate decisions needed for external systems.

## Warehouse writes

Insert new orders with their actual status. A concurrent insert can miss the current scan. To change existing unbilled orders, lock affected clients first in ascending ID order in the same transaction. Both implementations use `FOR NO KEY UPDATE`. Billing uses `NOWAIT` when locking the selected orders, so an order lock conflict aborts the group instead of silently omitting a line. Billed lines are immutable.

To import an existing unpaid invoice, insert the header and attach **all** its orders with one linking statement in the same transaction. Use the default deferred invoice constraint and leave `tpe.guard_keys` off. Keep imports separate from scheduled billing. PostgreSQL rejects a wrong owner, a wrong total or an invoice with no orders. The full checkout includes [Traditional import tests](../../stacks/traditional/tests/Feature/InvoiceLinksTest.php) and [TPE grouped validation tests](../../stacks/tpe/tests/Feature/GroupedInvoiceTest.php).

Use a fresh TPE database. Its schema has different invoice references and derived lists from Traditional. Do not mount a volume from one implementation into the other. Any migration needs an audited backfill, validation of every owner, amount and order list, and a tested recovery plan. Do not truncate individual tables to repair inconsistencies.

## Lifecycle

- `docker compose up` starts the Traditional API and scheduler, both live controllers, the gateway and their databases. Use Docker Compose 2.20.0 or later for `include`.
- `docker compose up app scheduler` starts only Traditional and its dependencies in the root project.
- [Standalone services](../../agents/README.md#standalone-services) use independent projects. From the root use `docker compose -f stacks/traditional/compose.yaml` or `docker compose -f stacks/tpe/compose.yaml` as the prefix for all commands, including `exec` and `down`. Replace port 8000 with 8001 in the API examples for TPE.
- Press **Ctrl+C** to stop foreground services, then run `docker compose down`. The regular PostgreSQL database and application key remain in their named volumes. The default project name is `warehouse-billing-review`. Use the same Compose project name and folder to reconnect to those volumes.
- `docker compose up --build` rebuilds after a code change.
- `docker compose logs setup app scheduler` shows startup, errors and billing results. Match a server error by its `request_id`.
- See [demo instructions](demo.md), [verification](verification.md) and [benchmarks](benchmark.md) for running isolated exercises.
