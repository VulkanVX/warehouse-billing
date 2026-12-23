# Operations

## Commands

| Command | Use |
|---|---|
| `invoices:generate` | Bill everything that is ready now. Safe to repeat. Add `--json` for a machine-readable summary. |
| `invoices:generate --if-due` | What the scheduler runs. Does nothing unless the latest Monday run is missing or unfinished. |
| `billing:reconcile` | Check balances, history, invoice totals and payments. Changes nothing. |

The summary has `clients`, `issued`, `paid`, `open`, `failed` and `collected`. A failed client gives a nonzero exit code and a log line with its ID. The other clients' work is kept.

If the whole run stops, for example because the database is gone, the output is `{"complete":false,"code":"billing_interrupted"}`. Earlier pages may have committed. The scheduler tries again within five minutes. A retry reports only its own collections.

## How the weekly run recovers

`billing_runs` holds one row per Monday.

- **No row:** the run never finished, so the next check scans every client. Orders that were already invoiced are skipped.
- **`pending` lists client IDs:** everyone else is done. Only these clients are retried, so later arrivals still wait for the next Monday.
- **`pending` is `[]`:** the week is closed.

A PostgreSQL advisory lock stops two checks from overlapping. PostgreSQL releases it if the process dies. A new installation starts with the current week closed, so the demo data waits for you to run the command.

## Architecture

- `app/Http` validates requests. `app/Accounts` handles top-ups, charges, stored replies and client history.
- `ClientTransaction` locks client rows in ID order. `WalletWriter` saves each balance change with its journal entry.
- `CandidateClients` finds clients with work, 500 at a time. A client with no new arrivals and an unaffordable oldest invoice is only counted.
- `InvoiceBatch` bills each page in one transaction. If a record on it is at fault, it bills those clients one by one. Clients locked by someone else are retried once at the end.
- `IssueInvoice` adds up and links the same locked orders. `SettleOpenInvoices` pays the oldest affordable invoices.
- `database/warehouse.sql` holds the tables, constraints and triggers.

## Warehouse writes

Adding new orders needs no special care.

To change existing orders, use one transaction and lock the affected `clients` rows first with `SELECT … ORDER BY id FOR UPDATE`. In PHP, `ClientTransaction::run` does this for one client. If a writer skips this step, billing postpones that client instead of dropping an order from the invoice.

To import an existing unpaid invoice, insert it and attach **all** its orders in one statement before committing. PostgreSQL rejects a wrong total or an invoice with no orders. See `tests/Feature/InvoiceLinksTest.php`.

## Lifecycle

- `docker compose down` stops the service and keeps the data.
- `docker compose up --build` rebuilds after a code change.
- `docker compose logs setup app scheduler` shows startup, errors and billing results. Match a server error by its `request_id`.
- `docker compose down -v` **deletes all data**. Use it to reset the demo.

`sh scripts/smoke.sh` tests a clean start, the API, the test suite and a restart in its own temporary project. It needs a POSIX host. The GitHub Actions workflow runs the same script.

The app uses PHP's built-in web server and demo credentials, and listens only on this computer. Use a real web server and backups in production.
