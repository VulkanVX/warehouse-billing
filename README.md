# Warehouse billing

Each week, the service invoices orders that have arrived and collects payment from each customer's prepaid EUR wallet. A top-up can settle an open invoice immediately. Built with Laravel 12, PHP 8.4 and PostgreSQL 17.

[Live demo](#live-demo) · [Offline demo](#offline-demo) · [Decisions](#decisions) · [API](#start-the-service) · [Tests](#tests) · [Performance](docs/weekly-benchmark.md) · [Integrations](docs/integrations.md)

## Live demo

Start Docker with Linux containers and Compose v2. In the extracted project folder, run this command in PowerShell or a terminal. The first build downloads dependencies. No separate PHP installation, external account or paid service is required.

```sh
docker compose -f compose.demo.yaml up --build --wait
```

Open **[127.0.0.1:8090](http://127.0.0.1:8090/)**. The HTML controls real Laravel requests, billing commands and PostgreSQL transactions. Each tab gets disposable sample data. Keep the demo and API on localhost. Both are unauthenticated.

| Try this | Check the result |
|---|---|
| **Bill now** | Three invoices issued, two paid, €47 collected. Mantas has €50 and owes €80. |
| **Add money** for Mantas (€30) → **Inspect backend** | The €80 invoice is paid. His balance is €0. Inspect the HTTP reply, SQL timings, commit and five changed records. |
| **Send again** | The saved reply returns with zero changed rows. |
| **Restart** → Austėja → enter 80 → **2 charges at once** | One 200, one 409 and €20 left. |

For a lost commit confirmation, open **Situations** and choose the first recovery example. For concurrent billing, choose **High load → Weekly billing · 10,000 payments**. Allow several minutes and several GiB for six million orders. [Walkthrough, expected totals and timing details](docs/demo.md)

**Restart** resets this tab. To stop only the demo and delete its dedicated weekly data volume, run

```sh
docker compose -f compose.demo.yaml down -v
```

## Offline demo

Open [demo/index.html](demo/index.html) directly in a browser from the extracted folder. The 12- and 61-step tours replay recorded data. **Simulation** runs in JavaScript without PHP or PostgreSQL.

## Decisions

Open [Decisions](http://127.0.0.1:8090/#decisions) in either demo, or press **Why** on a step. Search for “100 wallets”, “lost reply” or “workers” to see the reasoning, alternatives and measured costs. [Decision guide](docs/decisions.md) · [Architecture](docs/operations.md#architecture) · [Recovery](docs/operations.md#when-something-goes-wrong)

## Start the service

The regular API, scheduler and persistent database run separately from the demo. These commands start the service and bill the sample orders.

```sh
docker compose up --build --wait
docker compose exec app php artisan invoices:generate --json
```

Open [client 2](http://127.0.0.1:8000/clients/2) to see the open invoice. [PowerShell and curl examples](docs/operations.md#api-examples) · [OpenAPI](docs/openapi.yaml) · [Service lifecycle](docs/operations.md#lifecycle)

## Tests

Use a POSIX shell or WSL with Docker integration. Each run creates and removes its own temporary projects.

| Command | Coverage |
|---|---|
| `sh scripts/ci.sh` | Builds, migrations, smoke tests, PHPUnit, scale, restart, replay and demo checks |
| `WEEKLY_FULL=1 sh scripts/ci.sh` | All of the above plus the full weekly workload and reconciliation |

Look for 178 standard tests, 3 scale tests and a final live demo success message. GitHub’s recorded run was blocked before checkout by an account billing restriction. [CI status](docs/verification.md) · [Weekly payment latency](docs/weekly-benchmark.md)
