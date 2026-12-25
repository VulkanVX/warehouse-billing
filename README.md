# Warehouse billing

Each week, the service invoices orders that have arrived and collects payment from each customer's prepaid EUR wallet. A top-up can settle an open invoice immediately. Built with Laravel 12, PHP 8.4 and PostgreSQL 17.

[Live demo](#live-demo) · [Offline demo](#offline-demo) · [What is TPE?](#what-is-tpe) · [Decisions](#decisions) · [API](#start-the-service) · [Stop](#stop) · [Tests](#tests)

**[CI status](docs/verification.md#github-actions-and-independent-ci)** · An account-level restriction blocked GitHub Actions before checkout. All 181 tests passed locally with `sh scripts/ci.sh`.

## Live demo

1. [Download the project ZIP](https://github.com/VulkanVX/warehouse-billing/archive/refs/heads/main.zip) and extract it.
2. Start Docker with Linux containers and Compose **2.20.0 or later**.
3. Open a terminal in the folder containing `compose.yaml` and run

```sh
docker compose up
```

**Leave the terminal open.** The first build downloads dependencies. When the containers are ready, open [Traditional](http://127.0.0.1:8090/) (blue) or [TPE · Optimized](http://127.0.0.1:8090/tpe/) (purple). You can also choose either button in the [downloaded HTML](https://github.com/VulkanVX/warehouse-billing/releases/latest/download/warehouse-billing-demo.html) on the same computer. Look for a check mark and **Live · PostgreSQL**.

Both demos run the service’s Laravel payment and billing code against separate PostgreSQL databases. Switching starts a fresh warehouse. If the active stack goes offline, the page opens the other stack or a fresh simulation. It never replays interrupted payments.

The selected demo processes each payment. The other demo uses some memory while idle. [Run only one demo or upgrade an installation](docs/demo.md#startup-options) · [Does idle TPE slow Traditional?](docs/traditional-impact.md) · [How isolation works](docs/demo.md#what-runs)

| Try this | Check the result |
|---|---|
| **Bill now** | Three invoices issued, two paid, €47 collected. Mantas has €50 and owes €80. |
| **Add money** for Mantas (€30) → **Inspect backend** | The €80 invoice is paid. His balance is €0. Inspect the HTTP reply, SQL timings, commit and five changed records. |
| **Send again** | The saved reply returns with zero changed rows. |
| **Restart** → Austėja → enter 80 → **2 charges at once** | One 200, one 409 and €20 left. |

For a lost commit confirmation, open **Situations** and choose the first recovery example. **High load → Weekly billing · 10,000 payments** loads six million orders on demand. Allow several minutes and several GiB. Compare one stack at a time. [Walkthrough and expected totals](docs/demo.md)

## Offline demo

[Download the single HTML file](https://github.com/VulkanVX/warehouse-billing/releases/latest/download/warehouse-billing-demo.html) or open `demo/index.html` from the ZIP. **Short tour** (12 steps) and **Full tour** (61) replay recorded data. **Simulation** runs in JavaScript. All three work offline without Docker.

Click **Live demo** to check this computer's port 8090. If Docker is still starting, choose **Try again** or **Continue offline**.

## What is TPE?

With time left after completing the assignment, I profiled a payment from HTTP request to database commit. I built the **Theoretical Performance Engine** to see how much faster the same billing rules could run with long-lived Laravel workers and a scheduler that gives payments priority.

Open **[What is TPE?](http://127.0.0.1:8090/#tpe)** for charts and decisions. [Load tests](http://127.0.0.1:8090/#mixed) shows all eight pairs from one session. For 10,000 mixed payments the median server loop took **21.05 s on Traditional** and **2.88 s on TPE**. Both used memory-backed PostgreSQL with weekly billing off. [Results and reproduction](docs/matched-mixed.md)

In a separate disk-backed test with the same resident API, the adaptive scheduler cut median weekly billing time from **59.73 s to 23.35 s** at the cost of about **5% more PostgreSQL CPU time**. [Weekly trade-offs](docs/weekly-tpe.md) · [Integration and rollback](docs/resident.md)

## Decisions

**Why** explains the current step. **[Decisions](http://127.0.0.1:8090/#decisions)** covers the shared billing rules. **[What is TPE? → TPE decisions](http://127.0.0.1:8090/#tpe-decisions)** explains what changes when you switch, why, and how much it costs. [Decision guide](docs/decisions.md) · [Architecture](docs/operations.md#architecture) · [Recovery](docs/operations.md#when-something-goes-wrong)

## Start the service

The [regular API](http://127.0.0.1:8000/clients/1) and scheduler start with `docker compose up` and keep their original configuration. Neither demo can reset the regular wallets. Keep all interfaces on localhost. To run just the service from a stopped project, use `docker compose up app scheduler`.

To bill the regular sample orders, open a **second terminal in the same folder** and run

```sh
docker compose exec app php artisan invoices:generate --json
```

On fresh data, [client 2](http://127.0.0.1:8000/clients/2) now has an open €80 invoice. [API examples](docs/operations.md#api-examples) · [OpenAPI](docs/openapi.yaml) · [Service lifecycle](docs/operations.md#lifecycle)

## Stop

Press **Ctrl+C**, then run `docker compose down`. The regular database and application key stay in their volumes. Demo sessions are disposable.

## Tests

Use a POSIX shell or WSL with Docker integration. Each run creates and removes its own temporary projects.

| Command | Coverage |
|---|---|
| `sh scripts/ci.sh` | Builds, migrations, PHPUnit, scale, restart, replay, gateway and both live demos |
| `WEEKLY_FULL=1 sh scripts/ci.sh` | All of the above plus the full weekly workload and reconciliation |

Look for 178 standard tests, 3 scale tests and a final confirmation that the demo left the regular API unchanged. [Verification details](docs/verification.md) · [Weekly payment latency](docs/weekly-benchmark.md)

For TPE, see the [weekly regression, recovery tests and reproduction commands](docs/weekly-tpe.md) and the [earlier HTTP comparison](TheoreticalPerformanceEngine/core-report.html).
