# Warehouse billing

Customers keep a prepaid EUR balance. Once a week, a command invoices the orders that have arrived and takes the money from that balance. Built with Laravel 12, PHP 8.4 and PostgreSQL 17.

[Live demo](#live-demo) · [API quick start](#start-the-service) · [Decisions](#decisions) · [Recovery](#when-something-goes-wrong) · [Tests](#tests) · [Performance](docs/benchmark.md) · [Integration design](docs/integrations.md)

## Live demo

From the folder containing `compose.demo.yaml`, run this in PowerShell, Terminal or a Linux shell with Docker Compose v2 and Linux containers. The first build needs internet access to install the image dependencies.

```sh
docker compose -f compose.demo.yaml up --build --wait
```

Open **[the local playground](http://127.0.0.1:8090/)**. No separate PHP, database or API setup is needed.

1. Select **Bill now**. Two invoices are paid. Mantas has €50 and an open €80 invoice.
2. Leave Mantas and €30 selected. Choose **Add money**, then **Inspect backend**. See the request, Laravel action, SQL timings, commit and five changed records. His balance is now €0.
3. Choose **Send again**. The saved response comes back with zero changed rows.
4. Open **Situations** and try the first recovery example. Step through a real commit, an injected confirmation failure and a safe retry. For a race, reset the session, choose Austėja, enter 80 and select **2 charges at once**.
5. Select **High load → Weekly billing · 10,000 payments**. Watch six million orders load, then see payments and paid invoices rise together. The weekly command locks up to 100 wallets per transaction. Compare the longest wallet query with the slowest HTTP request, then expand a charge or top-up for SQL, wallet movement and the receipt. Allow several minutes and free disk space for the [isolated weekly fixture](docs/demo.md#weekly-billing-with-10000-payments).
6. For a smaller test, choose a count under **Payment scenarios**, then **Mixed payments**, **Duplicate requests** or **One busy wallet**.

The demo has its own databases. Restart resets just the current tab. To stop the demo and remove its dedicated weekly volume, run `docker compose -f compose.demo.yaml down -v`. [Demo guide and limitations](docs/demo.md)

**Offline** — open [demo/index.html](demo/index.html) from the extracted folder. The 12- and 61-step tours replay recorded data. The playground simulates actions in JavaScript. No server starts.

## Start the service

```sh
docker compose up
```

This starts the original API, scheduler and persistent database. The `setup` container creates the tables, adds the demo data and exits with code 0. Then open [client 1](http://127.0.0.1:8000/clients/1). Set `BILLING_PORT` to use another port. The service has no authentication. Keep it on loopback.

## Try it

Run these examples in a second terminal using a POSIX shell.

```sh
docker compose exec app php artisan invoices:generate

curl -s http://127.0.0.1:8000/clients/2

curl -s http://127.0.0.1:8000/clients/2/top-up -H 'Content-Type: application/json' -d '{"amount": 30}'

curl -s http://127.0.0.1:8000/clients/1/charge -H 'Content-Type: application/json' -d '{"amount": "5.25"}'
```

| Client | Balance | Seeded orders | After the first billing run |
|---|---:|---|---|
| 1 | €100 | arrived €20 and €15, problem €50 | €35 invoice paid, €65 left |
| 2 | €50 | arrived €80 | €80 invoice **open**, €50 left |
| 3 | €0 | ordered €12, problem €8 | no invoice |
| 4 | €12 | arrived €12 | €12 invoice paid, €0 left |

**Client 2 shows the main decision.** Adding €30 returns a balance of `"0.00"`, not `"80.00"`, because the top-up also pays the open €80 invoice. `settled_invoice_ids` in the response says which invoices were paid.

In PowerShell, use `curl.exe` for the GET request and `Invoke-RestMethod` for the POST requests.

```powershell
Invoke-RestMethod http://127.0.0.1:8000/clients/2/top-up -Method Post -ContentType application/json -Body '{"amount": 30}'
```

You can also import [docs/openapi.yaml](docs/openapi.yaml) into an API client.

The [original v1.0 offline demo](https://github.com/VulkanVX/warehouse-billing/releases/download/v1.0/warehouse-billing-demo.html) is also available separately.

## Decisions

### When the balance is lower than the invoice

| Decision | Why | What I didn't choose |
|---|---|---|
| The invoice is created and stays **open**. No money is taken. | The goods have arrived, so the debt is real and both sides should see it. | A negative balance gives credit nobody agreed to. A part payment leaves an invoice neither open nor paid. Skipping the invoice hides the debt. |
| A top-up pays open invoices straight away. | Customers top up to clear what they owe. Waiting for the next weekly run would only delay it. | Paying only during the weekly run. |
| The oldest invoice is paid first, and payment stops at the first one the balance can't cover. | The order is easy to explain, and small new invoices can't keep pushing back an old one. | Paying whichever invoices fit. |
| An open invoice doesn't reserve money. A manual charge can still spend the balance. | The task limits a charge only by the balance. | Refusing charges while an invoice is open. That would be one extra check in `Charge.php`. |

### Billing rules

| Decision | Why |
|---|---|
| A run makes one invoice per client from all arrived orders that aren't invoiced yet. | An order can be invoiced only once, so running the command again is safe. A problem order that arrives later is picked up by the next run. |
| "Every week" means Monday at 08:00 in Vilnius. | This is my assumption. It is set in one place, `WeeklyRun::dueAt()`. |
| The scheduler checks every five minutes whether Monday's run is still owed. | A job that starts only at 08:00 would lose a whole week if the server was down for that minute. |

### Technical choices

| Decision | Why | Cost |
|---|---|---|
| Money is stored as whole cents. | Floats can't hold every cent exactly. | Amounts are converted at the API edge. |
| Every write locks the client's row first. | Two €80 charges on a €100 balance can't both succeed. | Writes for one client wait for each other. Other clients aren't affected. |
| Billing uses SQL instead of Eloquent. | One statement locks, adds up and links the same orders, so the total always matches the lines. | The queries depend on PostgreSQL. |
| Billing scans 500 candidates at a time. Scheduled checks commit up to 100 wallets together. Manual billing keeps the 500-wallet limit. | Smaller weekly transactions release wallet locks sooner for concurrent payments. [Measured trade-offs](docs/weekly-benchmark.md#weekly-transaction-size) | More commits can lengthen the weekly job. A single busy wallet can still delay a payment. |
| The database also enforces the rules. | Warehouse imports may not go through this code. | There are triggers to maintain. |
| Every balance change is also written to `wallet_entries`. | `billing:reconcile` can prove each balance from its history. | One extra row per change. |
| `Idempotency-Key` is optional on both POST routes. | If a reply is lost, sending the same key again can't move the money twice. | Stored replies are kept forever in this demo. |

## When something goes wrong

| Event | What happens |
|---|---|
| The service is down on Monday morning | The next healthy five-minute check catches up to the latest due Monday. |
| Billing or the database dies halfway | Committed groups survive even partway through a scan page. Uncommitted work rolls back. The next due check resumes from the remaining work. |
| A wallet is busy or a known data error affects a client | Billing defers busy wallets and records unresolved clients for retry. A system error can interrupt the whole run. |
| A connection drops during payment | A 503 or missing response can follow a commit. Retry with the same client, operation, amount and key. Investigate an unkeyed write before repeating it. |
| Records don't add up | A daily check logs them. The service keeps running for everyone else. |

It can't recover from a lost disk, because this exercise has no backups. A client with damaged records needs a person to correct them.

## API

| Route | Result |
|---|---|
| `POST /clients/{id}/top-up` with `{"amount": "30.00"}` | New balance and the invoices it paid |
| `POST /clients/{id}/charge` with `{"amount": "5.25"}` | New balance, or 409 `insufficient_funds` with the shortfall |
| `GET /clients/{id}` | Balance and invoices, newest first |

Amounts can be JSON numbers or strings with up to two decimals. Errors are JSON with a `code`. Paging, limits and all error codes are in [docs/openapi.yaml](docs/openapi.yaml).

## Tests

For the complete local CI run, use `sh scripts/ci.sh` in a POSIX shell with Compose. It creates and removes two temporary stacks. [Verification and GitHub Actions status](docs/verification.md)

To send **10,000 real HTTP payments during a due weekly run**, use `python3 scripts/weekly-benchmark.py ../weekly-results`. This builds the regular service with a fresh PostgreSQL volume, checks the ledger, restarts the database and verifies replay. Allow space for six million synthetic orders. [Workload, measurements and trade-offs](docs/weekly-benchmark.md)

For individual checks on a running service, use the commands below.

```sh
docker compose exec app php artisan test
docker compose exec app php artisan test tests/Scale
docker compose exec app php artisan billing:reconcile
```

Run them one after another. The test suites reset `warehouse_test`. Reconciliation reads the application database.

To read the code, start with `app/Billing/InvoiceBatch.php` and `app/Wallet/WalletWriter.php`. [docs/operations.md](docs/operations.md) covers the architecture, warehouse imports and resetting the demo.

Authentication, real payments, refunds and tax documents are outside this exercise.
