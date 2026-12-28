# Warehouse Billing · Developer guide

[Demo](../docs/agents/demo.md) · [API](../docs/agents/operations.md) · [OpenAPI](../docs/openapi.yaml) · [Decisions](../docs/agents/decisions.md) · [Benchmarks](../docs/agents/benchmark.md) · [Tests](../docs/agents/verification.md) · [Integrations](../docs/agents/integrations.md)

## Run it

The **review ZIP** is a clean Git archive with a [short verification record](../docs/verification.txt). It includes both services and demos. Tests, CI, developer tooling and the `agents/` guides stay in the **full checkout**.

In either version, open a terminal beside [compose.yaml](../compose.yaml). Use Docker with Linux containers and Compose 2.20 or newer.

```sh
docker compose up
```

The first build downloads dependencies. The setup job migrates and seeds the database, then exits with code 0. Leave Compose running. Open a link on this computer once the services are healthy.

| Where | What | Data |
|---|---|---|
| [Traditional](http://127.0.0.1:8090/) | Blue. Laravel starts per request. Weekly billing runs serially. | Fresh sample warehouse per session. |
| [TPE](http://127.0.0.1:8090/tpe/) | Purple. Resident PHP workers and adaptive weekly billing. | Independent sessions using the TPE implementation. |
| [Client 2](http://127.0.0.1:8000/clients/2) | Traditional API and scheduler. | Separate persistent PostgreSQL volume. |

**Use synthetic data only.** Ports bind to loopback. The API has no caller authentication. Switching demo engines leaves the service on port 8000 unchanged. See [port overrides](../docs/agents/verification.md#ports-and-startup) if necessary.

## Review it in two minutes

1. Choose **Bill now**. Mantas has €50 and owes €80. Add €30 to his wallet. The invoice is paid and the balance becomes €0.
2. Open **Inspect backend** and review **Execution details**. Check the HTTP response, SQL and balances. **Send again** returns the saved reply without a second credit.
3. Switch engines for a fresh example. Open [What is TPE?](../demo/index.html#tpe) and choose **Try the demo**, [Compare all 49 metrics](../demo/index.html#comparison) or [Review the code diff](../demo/index.html#engine-diff).
4. Read [Shared decisions](../demo/index.html#decisions) for financial rules and [TPE decisions](../demo/index.html#decisions/tpe) for optimizations, alternatives and costs.

**Offline.** Open [demo/index.html](../demo/index.html) in a browser. One self-contained file includes the recorded tours, local simulation, measurements and code diff. Choose **Live demo** to check for Docker services on this computer.

**Under load.** The [comparison](http://127.0.0.1:8090/comparison) shows recorded results for four workloads. **High load → Weekly billing** runs a fresh exercise with six million orders and 10,000 payments. Allow several minutes and free disk space.

## Check and stop

In either version, run `docker compose exec app php artisan billing:reconcile` in a second terminal to check the persistent accounts.

**Full checkout only.** Use `docker compose exec app php vendor/bin/phpunit` for the Traditional suite or `sh scripts/ci.sh` in a POSIX shell or WSL for both services and both demos. See [verification](../docs/agents/verification.md) for the full weekly exercise.

Press **Ctrl+C** in the first terminal and run `docker compose down`. The API database and key persist.

## Standalone services

I revised the architecture so you can copy [stacks/traditional](../stacks/traditional/) or [stacks/tpe](../stacks/tpe/) and run `docker compose up --build` inside that folder. Each has a complete Laravel application, Dockerfile, Compose file and schema. Neither service needs the other folder or the demo.

From the project root, choose the service you want.

| API | Start without the demos |
|---|---|
| [Traditional · 8000](http://127.0.0.1:8000/clients/2) | `docker compose -f stacks/traditional/compose.yaml up --build` |
| [TPE · 8001](http://127.0.0.1:8001/clients/2) | `docker compose -f stacks/tpe/compose.yaml up --build` |

Use the Traditional command **instead of** the root launch because both use port 8000. The optional TPE project `warehouse-tpe-review` can run alongside either. Keep their volumes separate. The schemas differ and there is no automatic conversion. Reuse the same `-f` argument for `exec` and `down`.

## Architecture and request flow

- Open [Project map](../demo/index.html#architecture) beside **Decisions** or from any guide tab. The map shows PHP and SQL line counts for each service. **Show supporting files** adds the rest of the checkout or just the review ZIP.
- [End-to-end flow](../demo/index.html#process) follows a request through billing, wallet locks, settlement and recovery. [Open the SVG](../docs/system-flow.svg) for a full-size view.

The browser timer includes the controller and round trip. HTTP, Laravel and SQL durations overlap. A row-lock wait can be inside query time, and commit can wait for PostgreSQL storage.

## Find the implementation

- In each stack, `app/Accounts` handles payments and receipts, `app/Billing` runs invoicing and settlement, and `database` contains constraints, triggers and reconciliation.
- TPE's [runtime](../stacks/tpe/runtime/) manages resident PHP HTTP workers. [WeeklyPace](../stacks/tpe/app/Billing/WeeklyPace.php) schedules billing groups. [PostgreSQL](../stacks/tpe/database/warehouse.sql) validates linked orders and invoice ownership.
- The [root Compose file](../compose.yaml) starts Traditional and [both demos](../compose.dual.yaml). [demo](../demo/) holds the HTML controller and isolated workloads. In a full checkout, [scripts/project-map.py](../scripts/project-map.py) generates the embedded map. Run `python3 scripts/project-map.py --check` to verify it.
