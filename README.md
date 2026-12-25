# Warehouse billing

Each week, the service invoices orders that have arrived and collects payment from each customer's prepaid EUR wallet. A top-up can settle an open invoice immediately. Built with Laravel 12, PHP 8.4 and PostgreSQL 17.

[Live demo](#live-demo) · [Offline demo](#offline-demo) · [Decisions](#decisions) · [API](#start-the-service) · [Stop](#stop) · [Tests](#tests) · [Performance](docs/weekly-benchmark.md) · [Integrations](docs/integrations.md)

**[CI status](docs/verification.md#github-actions-and-independent-ci)** · An account-level restriction blocked GitHub Actions before checkout. All 181 tests passed locally with `sh scripts/ci.sh`.

## Live demo

1. Get the [latest source on GitHub](https://github.com/VulkanVX/warehouse-billing) with **Code → Download ZIP** and extract it, or run `git clone https://github.com/VulkanVX/warehouse-billing.git`.
2. Start Docker with Linux containers. Check `docker compose version` for **2.20.0 or later**. The project uses Compose `include`.
3. Open PowerShell or a terminal **in the folder containing `compose.yaml`** and run

```sh
docker compose up
```

**Leave this terminal open.** The first build downloads dependencies. Once the containers start, click **Live demo** in the [downloaded HTML](https://github.com/VulkanVX/warehouse-billing/releases/latest/download/warehouse-billing-demo.html) or open **[127.0.0.1:8090](http://127.0.0.1:8090/)**. **Live · PostgreSQL** confirms the connection. No local PHP installation, credentials or paid services are required.

**The live demo runs the same Laravel payment and billing code as the [regular service](http://127.0.0.1:8000/clients/1).** Open the HTML on the computer running Docker. Port 8090 uses private Laravel workers and isolated PostgreSQL data, so it works independently of port 8000. Resetting the demo leaves the regular wallets untouched. [How it works](docs/demo.md#what-runs)

Switch between **Offline demo** and **Live demo** in the header. Returning resumes the same warehouse while the session is active. Idle sessions expire after 30 minutes. Use **Restart** for fresh data. [Startup options and port conflicts](docs/demo.md#startup-options)

| Try this | Check the result |
|---|---|
| **Bill now** | Three invoices issued, two paid, €47 collected. Mantas has €50 and owes €80. |
| **Add money** for Mantas (€30) → **Inspect backend** | The €80 invoice is paid. His balance is €0. Inspect the HTTP reply, SQL timings, commit and five changed records. |
| **Send again** | The saved reply returns with zero changed rows. |
| **Restart** → Austėja → enter 80 → **2 charges at once** | One 200, one 409 and €20 left. |

For a lost commit confirmation, open **Situations** and choose the first recovery example. The large workload starts only when you choose **High load → Weekly billing · 10,000 payments**. Allow several minutes and several GiB for six million orders. [Walkthrough and expected totals](docs/demo.md)

## Offline demo

Choose **Offline demo** or open [demo/index.html](demo/index.html) from the extracted folder. **Short tour** (12 steps) and **Full tour** (61) replay recorded data. Select a numbered action icon to jump. **Simulation** runs in JavaScript. Both work offline without Docker.

From the file, click **Live demo**. It checks `127.0.0.1:8090` on this computer and opens the live controls in the same tab when ready. Otherwise, follow the startup instructions and click **Try again**, or **Continue offline**.

## Decisions

Select **Decisions** in either demo or press **Why** on a step. Search for “100 wallets”, “lost reply” or “workers” to see alternatives and measured costs. [Open live Decisions](http://127.0.0.1:8090/#decisions) · [Decision guide](docs/decisions.md) · [Architecture](docs/operations.md#architecture) · [Recovery](docs/operations.md#when-something-goes-wrong)

## Start the service

The API and scheduler already run with `docker compose up`. Both web interfaces are unauthenticated. Keep them on localhost. To start only the regular service and its dependencies from a stopped project, use `docker compose up app scheduler`.

To bill the regular sample orders, open a **second terminal in the same folder** and run

```sh
docker compose exec app php artisan invoices:generate --json
```

On fresh data, [client 2](http://127.0.0.1:8000/clients/2) now has an open €80 invoice. [API examples](docs/operations.md#api-examples) · [OpenAPI](docs/openapi.yaml) · [Service lifecycle](docs/operations.md#lifecycle)

## Stop

Press **Ctrl+C** in the first terminal, then run `docker compose down`. The regular database and application key stay in their volumes. Demo sessions are disposable.

## Tests

Use a POSIX shell or WSL with Docker integration. Each run creates and removes its own temporary projects.

| Command | Coverage |
|---|---|
| `sh scripts/ci.sh` | Builds, migrations, smoke tests, PHPUnit, scale, restart, replay and demo checks |
| `WEEKLY_FULL=1 sh scripts/ci.sh` | All of the above plus the full weekly workload and reconciliation |

Look for 178 standard tests, 3 scale tests and a final confirmation that the demo left the regular API unchanged. [Verification details](docs/verification.md) · [Weekly payment latency](docs/weekly-benchmark.md)
