# A smaller request path on the existing billing core

[Matched results](../TheoreticalPerformanceEngine/core-report.html) · [API contract](openapi.yaml) · [Integration boundaries](integrations.md) · [Recovery](operations.md)

## Two local demos

From the project root, `docker compose up` starts both live demos through a loopback gateway, alongside the original API and scheduler. Select **What is TPE?** for the measured comparisons and design decisions. Select the active stack for implementation details or the other stack to start a separate warehouse.

| Stack | Default address | Execution |
|---|---|---|
| Blue **Traditional** | [127.0.0.1:8090](http://127.0.0.1:8090/) | Laravel starts per request. Scheduled billing processes groups serially. |
| Purple **TPE · Optimized** | [127.0.0.1:8090/tpe/](http://127.0.0.1:8090/tpe/) | Resident Laravel workers and adaptive weekly billing in a separate sandbox. |
| Regular API | [127.0.0.1:8000/clients/1](http://127.0.0.1:8000/clients/1) | Original service and scheduler. Switching the demo leaves this service untouched. |

The downloaded HTML displays both choices without contacting either service until clicked. Each demo has a temporary playground and a separate disk-backed weekly test cluster. The [startup options](demo.md#startup-options) include a lighter service-only launch, single-stack demos and a comparison without the regular API. [Connection and recovery](demo.md#connection-status)

The optimized demo keeps two private listeners for manual actions and provisions extra listeners for the duration of a load test. Private requests must carry a controller-generated database ID and trace ID. Each worker discards its database connection before changing session databases. Weekly payment workers share one disk-backed test database for the duration of a run. Trace listeners are installed once and reset their data each request. Only the demo enables the acknowledgement-loss hook. PHP command-line billing and reconciliation still run through Artisan.

The two permanent demo listeners each load Laravel once. They keep the loaded application in memory without maintaining a private CLI opcode cache per listener. The regular API, resident service and temporary high-load workers keep their existing PHP settings. Only the temporary playground clusters use the smaller shared buffer pool and WAL segments. Weekly billing still runs on persistent storage.

## Which layer changes?

| Component | Traditional | Resident R |
|---|---|---|
| HTTP process | PHP development server | Workerman 5.2.4, one synchronous request per worker, four workers by default |
| Boot | Bootstrap Laravel per request | Bootstrap after fork and reuse the kernel |
| Input and errors | Original controller and request validation | Same files, with host, origin and optional token checks before the kernel |
| Posting | Charge / TopUp → AccountWrite → ClientTransaction → WalletWriter | Same classes, cents, wallet order, journal and saved receipts |
| Billing | 500-client candidate pages, 100 wallets per scheduled commit | Same limits, command, clock and checkpoints. [Indexed linking and bounded parallel work](weekly-tpe.md) when enabled. |
| Database | PostgreSQL, existing migration and application key | Same PostgreSQL tables, indexes, cursor signatures and transaction boundaries |

Keep R small. Use the existing Laravel classes as the only business implementation in this deployment. It needs no new database function, queue, ledger copy, Redis, broker or C++ installation. Session cleanup discards a failed connection, clears request-scoped instances and checks for an unfinished transaction. Requests have a finite lifetime and bounded input. The private controller owns temporary process lifetimes. After a response is lost, retry the same intent with its original key. Never infer rollback from a disconnect.

The SQL-function, C++ and SQLite variants stay separate for measurement. E uses a different data model and one writer across wallets. Do not mount E over PostgreSQL or send payments to two engines.

## Pilot the API without moving records

Use a nonproduction copy and a current backup first. This example relies on Docker Compose with Linux containers. Keep the same Compose project name and working directory across changes. Select an unused BILLING_PORT before starting if 8000 is occupied. No demonstration endpoint is needed for API integration.

1. Establish a baseline with `docker compose up -d --wait app scheduler`. Save an idempotent debit, an insufficient-funds reply and a client invoice page. Check `docker compose exec app php artisan billing:reconcile`.
2. Supply a high-entropy TPE_BEARER through the local shell or deployment secret manager. For a private local test in PowerShell, use `$env:TPE_BEARER = [Guid]::NewGuid().ToString("N") + [Guid]::NewGuid().ToString("N")`. On Linux or macOS use `export TPE_BEARER="$(openssl rand -hex 32)"`. Keep it out of Git, logs and screenshots. Anyone who controls Docker can inspect container environment variables.
3. Drain requests and wait for any active billing run to finish. Recreate the API and single scheduler in the same project. Keep the database running. To retain serial billing with the original query set `TPE_WEEKLY=0` before the command.

```sh
docker compose -f compose.yaml -f compose.resident.yaml up -d --wait --build --no-deps app scheduler
```

Supply `Authorization: Bearer <token>` to this protected API. In PowerShell, for example, use the following local read.

```powershell
Invoke-RestMethod 'http://127.0.0.1:8000/clients/1' -Headers @{Authorization="Bearer $env:TPE_BEARER"}
```

Replay the original keys, compare exact bodies and check the same invoice page. Confirm that the original ledger and receipt counts are unchanged. Reconcile again. An automated drill is available with `python3 TheoreticalPerformanceEngine/cutover.py` from the project root. It always creates and removes its own throwaway project.

**Rollback.** Drain requests and let billing finish. Restore both processes with `docker compose up -d --wait --build --no-deps app scheduler`. Replay a key written under R and verify the journal. Keep the gateway's access checks active because the original PHP service has no built-in authentication. Avoid a volume reset or a second scheduler. Changes to credentials, certificates and application configuration require a controlled worker restart.

## Private deployment boundary

The shipped fixture credentials and demo are local only. The optional API has a shared bearer check. This check grants access across the test API. It does not implement tenant permissions, operator identity or provider callback verification. Keep a company gateway between all callers and billing. Require authenticated TLS, authorize each caller for the selected client and action, rate-limit by caller, bound queues and log correlation IDs without credentials. A local reverse proxy should set a permitted loopback Host, supply the backend token and enforce browser-origin policy. Keep PostgreSQL private, rotate test secrets before staging and restrict the billing role. Check the [OWASP REST guidance](https://cheatsheetseries.owasp.org/cheatsheets/REST_Security_Cheat_Sheet.html) and [Docker port publishing rules](https://docs.docker.com/engine/network/port-publishing/). Use a current Docker release. Docker documents a localhost publishing caveat on versions earlier than 28.

Ask the existing system owners to verify their client identity mapping, authentication, callback signatures, retry guarantees, chart of accounts, time zone and reconciliation rules against a staging clone. Equinox WMS, Montonio, Swedbank and accounting flows are documented in the [integration notes](integrations.md). None was contacted or certified. No third-party SDK or speculative provider logic is in the payment transaction.

Before production, repeat recovery with representative backups, observe database pool size and worker memory under realistic traffic, test access revocation, capacity limits, failover and a restore drill. The local tests cover process failures and deterministic replays. They cannot establish behavior during power loss or certify an unseen platform.
