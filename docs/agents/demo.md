# Try Warehouse Billing

[Start here](../../agents/README.md) · [Offline tours](#offline-walkthrough) · [High load](#try-concurrent-work) · [Compare the engines](../../demo/index.html#comparison)

## Start

Use the extracted review ZIP or the full checkout. Open a terminal beside [compose.yaml](../../compose.yaml) and run this command with Docker, Linux containers and Compose 2.20 or newer.

```sh
docker compose up
```

Leave it running. The first build downloads dependencies. Check `docker compose ps -a` in another terminal. The setup job should exit with code 0. Once the controllers are healthy, open either link on the same computer.

| Entry point | What runs | Where changes go |
|---|---|---|
| [Blue · Traditional](http://127.0.0.1:8090/) | Laravel boots for each HTTP request. Scheduled billing runs serially. | Traditional's disposable playground or its separate weekly database. |
| [Purple · TPE](http://127.0.0.1:8090/tpe/) | Resident Laravel workers and adaptive weekly billing use the standalone TPE code. | TPE's own disposable playground or its separate weekly database. |
| [Regular API · client 2](http://127.0.0.1:8000/clients/2) | The Traditional service and its scheduler. | Persistent PostgreSQL volume. Neither demo writes here. |

The [optional standalone TPE API](../../agents/README.md#standalone-services) listens on port 8001 when started separately. Neither demo needs it.

Port 8090 belongs to the [local gateway](../../compose.dual.yaml). Both demo engines run at once. The gateway routes an action to one engine only. The engine selector appears only in Live demo. A check mark identifies the selected engine. Switching engines opens a fresh warehouse. No orders, payments or test runs move between engines. No credentials or database address are required.

## Try a payment and a retry

1. Confirm **Live · PostgreSQL**, then choose **Bill now**. Mantas has €50 and owes €80.
2. Select Mantas, enter `30.00` and choose **Add money**. The €30 credit and €80 invoice settlement leave €0.
3. Choose **Inspect backend**. In **Execution details**, expand a SQL statement. Compare the HTTP response, credit, settlement, invoice and balance. The HTTP duration includes server work and waits. Laravel and query times overlap. Failed statements can be absent from the query trace.
4. Choose **Send again**. The same key returns the saved reply without another credit. Open **Situations** to try a lost confirmation or competing charges. A missing reply can follow a commit.
5. Refresh [regular client 2](http://127.0.0.1:8000/clients/2) to verify isolation. **Restart** replaces this tab's sample database.

## Try concurrent work

Select **High load**. Run one engine at a time for a useful comparison because both share the computer's CPU, memory and storage.

- **Mixed payments**, **Duplicate requests** and **One busy wallet** use four private HTTP workers and a fresh temporary database. Choose 100, 1,000 or 10,000 requests. The server drives batches and the browser polls for progress. **Stop after batch** can allow a final batch to finish.
- **Weekly billing** creates six million arrived orders for 150,000 customers on disk-backed PostgreSQL. Four streams submit 5,000 top-ups and 5,000 charges while the actual scheduled command runs. Allow several minutes and free disk space. Watch progress, expand a sample request and confirm both overlap and reconciliation. The job may continue after the last payment.
- A verified weekly run has 10,000 receipts, 10,000 payment entries, 150,000 paid invoices, €600,000 collected and €2,400,000 across wallets. Interrupted or incomplete runs remain unverified. Starting again creates a fresh fixture.

The latency panel measures individual internal HTTP calls. Browser elapsed time also includes preparation, queueing and polling. With 10,000 responses, p99.9 is the 9,990th duration in ascending order. The slowest response is shown separately. The [recorded benchmark](benchmark.md) uses a continuous payment rate and a different time window.

## Offline walkthrough

Open [demo/index.html](../../demo/index.html) directly in a browser. The tours, project map, flow, measurements and code diff work from this single file. **Short tour** and **Full tour** replay 12 and 61 recorded steps. Use the timeline icons, horizontal scrollbar and **Why** to explore. **Simulation** runs a local JavaScript model.

| Tab | What to explore |
|---|---|
| [What is TPE?](../../demo/index.html#tpe) | Choose **Try the demo**, [Compare all 49 metrics](../../demo/index.html#comparison) or [Review the code diff](../../demo/index.html#engine-diff). |
| [Shared decisions](../../demo/index.html#decisions) | See why both engines handle shortfalls, wallet locks and lost replies the same way. |
| [TPE decisions](../../demo/index.html#decisions/tpe) | Review the changes to PHP workers, scheduling and storage, including alternatives and measured costs. |

Choose [Project map](../../demo/index.html#architecture) beside **Decisions** in the header or from any guide tab to compare physical lines of PHP and SQL in each service. Choose **Show supporting files** to include the demo, configuration, generated lockfiles and development files. **Review ZIP** limits the expanded view to the files included in the download. [End-to-end flow](../../demo/index.html#process) traces a payment, weekly billing and recovery in [one diagram](../system-flow.svg). Offline actions cannot change PostgreSQL.

Opening the file alone makes no network requests. **Live demo** checks the local gateway and can use an available controller. Once connected, choose **Traditional** or **TPE** to switch engines. If the check fails, the file shows startup instructions. The browser cannot start Docker. If local probes are blocked, open the HTTP links above directly. With Docker running, [the comparison](http://127.0.0.1:8090/comparison) also opens directly on the gateway.

From a connected page, **Offline demo** opens the tours inside the tab. **Live demo** returns to the same live session while it remains available. Changing engines or reloading the live page starts a new session.

## Connection and shutdown

- A visible live page checks readiness roughly every four seconds. A lost connection can open a fresh warehouse on the other engine or a local simulation if both go offline. The browser never automatically resends a payment. An interrupted write might already have committed on the original engine.
- Idle sessions expire after 30 minutes. **End session** releases the playground. An abrupt browser exit can leave cleanup until a later controller request. Only use synthetic data on a trusted local machine.
- A busy port 8000 does not change how the gateway executes billing. To start both demos without the regular API, run `docker compose -f compose.dual.yaml up --build` from a stopped project. To change either host port see [verification](verification.md).
- Press **Ctrl+C** and run `docker compose down`. For the demo-only command use `docker compose -f compose.dual.yaml down`. Named volumes remain on disk.
