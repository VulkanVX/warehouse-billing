# Warehouse billing

Customers keep a prepaid EUR balance. Once a week, a command invoices the orders that have arrived and takes the money from that balance. Built with Laravel 12, PHP 8.4 and PostgreSQL 17.

## Start

```sh
docker compose up
```

You need Docker Compose v2 with Linux containers, and nothing else. The first build takes a minute or two. The `setup` container creates the tables, adds the demo data and exits with code 0, which is expected. Then open [client 1](http://127.0.0.1:8000/clients/1). Set `BILLING_PORT` to use another port.

## Try it

In a second terminal:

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

In PowerShell, use `curl.exe` for the GET request. For the POST requests, use this form:

```powershell
Invoke-RestMethod http://127.0.0.1:8000/clients/2/top-up -Method Post -ContentType application/json -Body '{"amount": 30}'
```

You can also import [docs/openapi.yaml](docs/openapi.yaml) into an API client.

To look around without installing anything, download the [offline demo](https://github.com/VulkanVX/warehouse-billing/releases/latest/download/warehouse-billing-demo.html). It is one HTML file that shows what each request changes in the database. It is an extra, not part of the service.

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
| Billing handles 500 clients per transaction. | 10,000 clients took about 1 second instead of 18. | If a page fails, its clients are billed one by one. |
| The database also enforces the rules. | Warehouse imports may not go through this code. | There are triggers to maintain. |
| Every balance change is also written to `wallet_entries`. | `billing:reconcile` can prove each balance from its history. | One extra row per change. |
| `Idempotency-Key` is optional on both POST routes. | If a reply is lost, sending the same key again can't move the money twice. | Stored replies are kept forever in this demo. |

## When something goes wrong

| Event | What happens |
|---|---|
| The service is down on Monday morning | Billing starts within five minutes of it coming back. |
| Billing or the database dies halfway | Finished pages stay, the current one rolls back, and the containers restart. The next check bills the rest. |
| A client's records are locked or damaged | Only that client is skipped and logged. It is retried every five minutes. |
| The database is unreachable, or the connection drops mid-payment | The API returns 503 and nothing is half saved. Billing tries again at the next check. |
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

```sh
docker compose exec app php artisan test
docker compose exec app php artisan test tests/Scale
docker compose exec app php artisan billing:reconcile
```

Run them one after another. They use a separate `warehouse_test` database. [docs/verification.md](docs/verification.md) lists what was checked, including the crash tests.

To read the code, start with `app/Billing/InvoiceBatch.php` and `app/Wallet/WalletWriter.php`. [docs/operations.md](docs/operations.md) covers the architecture, warehouse imports and resetting the demo.

Authentication, real payments, refunds and tax documents are outside this exercise.
