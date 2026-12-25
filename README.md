# Warehouse billing

Each week, the service invoices orders that have arrived and collects payment from each customer's prepaid EUR wallet. A top-up can settle an open invoice immediately. Built with Laravel 12, PHP 8.4 and PostgreSQL 17.

[Live demo](#live-demo) · [Offline demo](#offline-demo) · [Decisions](#decisions) · [API](#start-the-service) · [Tests](#tests) · [Performance](docs/weekly-benchmark.md) · [Integrations](docs/integrations.md)

**[CI status](docs/verification.md#github-actions-and-independent-ci)** · An account-level restriction blocked GitHub Actions before checkout. All 181 tests passed locally with `sh scripts/ci.sh`.

## Live demo

Extract the ZIP. Start Docker with Linux containers and Compose v2. Open PowerShell or a terminal **in the `warehouse-billing` folder containing `compose.demo.yaml`**. The first build downloads dependencies.

```sh
docker compose -f compose.demo.yaml up --build --wait
```

Open **[127.0.0.1:8090](http://127.0.0.1:8090/)**. **Live · PostgreSQL** confirms the connection. No credentials, URL settings or separate API startup are needed. The controller runs real Laravel requests and billing commands on disposable sample data for this tab. The regular service on port 8000 has its own data. Keep both on localhost.

Switch between **Offline demo** and **Live demo** in the header. Returning resumes the same warehouse while the session is active. Idle sessions expire after 30 minutes. Use **Restart** for fresh data. [Connection status and troubleshooting](docs/demo.md#connection-status)

| Try this | Check the result |
|---|---|
| **Bill now** | Three invoices issued, two paid, €47 collected. Mantas has €50 and owes €80. |
| **Add money** for Mantas (€30) → **Inspect backend** | The €80 invoice is paid. His balance is €0. Inspect the HTTP reply, SQL timings, commit and five changed records. |
| **Send again** | The saved reply returns with zero changed rows. |
| **Restart** → Austėja → enter 80 → **2 charges at once** | One 200, one 409 and €20 left. |

For a lost commit confirmation, open **Situations** and choose the first recovery example. For concurrent billing, choose **High load → Weekly billing · 10,000 payments**. Allow several minutes and several GiB for six million orders. [Walkthrough, expected totals and timing details](docs/demo.md)

To stop the demo and remove its weekly test data, run

```sh
docker compose -f compose.demo.yaml down -v
```

## Offline demo

Choose **Offline demo** or open [demo/index.html](demo/index.html) directly without Docker. **Short tour** (12 steps) and **Full tour** (61) replay recorded data. Select a number on the progress bar to jump. **Simulation** runs in JavaScript.

From the file, click **Live demo**. It checks `127.0.0.1:8090` on this computer and opens the live controls in the same tab when ready. Otherwise, follow the startup instructions and click **Try again**, or **Continue offline**.

## Decisions

Select **Decisions** in either demo or press **Why** on a step. Search for “100 wallets”, “lost reply” or “workers” to see alternatives and measured costs. [Open live Decisions](http://127.0.0.1:8090/#decisions) · [Decision guide](docs/decisions.md) · [Architecture](docs/operations.md#architecture) · [Recovery](docs/operations.md#when-something-goes-wrong)

## Start the service

The regular API, scheduler and persistent database run separately from the demo. These commands start the service and bill the sample orders.

```sh
docker compose up --build --wait
docker compose exec app php artisan invoices:generate --json
```

Open [client 2](http://127.0.0.1:8000/clients/2) to see the open invoice. Stop with `docker compose down` to retain the data. [API examples](docs/operations.md#api-examples) · [OpenAPI](docs/openapi.yaml) · [Service lifecycle](docs/operations.md#lifecycle)

## Tests

Use a POSIX shell or WSL with Docker integration. Each run creates and removes its own temporary projects.

| Command | Coverage |
|---|---|
| `sh scripts/ci.sh` | Builds, migrations, smoke tests, PHPUnit, scale, restart, replay and demo checks |
| `WEEKLY_FULL=1 sh scripts/ci.sh` | All of the above plus the full weekly workload and reconciliation |

Look for 178 standard tests, 3 scale tests and a final live demo success message. [Verification details](docs/verification.md) · [Weekly payment latency](docs/weekly-benchmark.md)
