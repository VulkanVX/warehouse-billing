# Local demonstration

## Start

On [GitHub](https://github.com/VulkanVX/warehouse-billing), choose **Code → Download ZIP** and extract it, or run `git clone https://github.com/VulkanVX/warehouse-billing.git`. Open a terminal in the folder containing [compose.yaml](../compose.yaml). Use Docker with Linux containers and Compose **2.20.0 or later** for `include`. Check with `docker compose version`.

```sh
docker compose up
```

Keep the terminal open. The first build downloads dependencies. Open or refresh [the demo](http://127.0.0.1:8090/) once the containers start. The [regular API](http://127.0.0.1:8000/clients/1) and scheduler start alongside the demo. In a second terminal in the same folder, use `docker compose ps` to check readiness or `docker compose logs --tail 60` for startup errors. A successful `setup` exits with code 0.

## Startup options

| What you need | Command from the project folder | What runs |
|---|---|---|
| Both interfaces | `docker compose up` | Persistent service on 8000 and disposable playground on 8090 |
| Regular service only | `docker compose up app scheduler` | API, scheduler, setup and regular PostgreSQL |
| Standalone demo | `docker compose -f compose.demo.yaml up --build --wait` | The original demo-only project, detached on 8090 with its own databases |

Choose one launch mode from a stopped project. The combined launch keeps three extra containers running even when the demo is idle. The six-million-order fixture and four weekly payment workers start on demand.

The standalone demo uses a different Compose project. If an earlier standalone demo occupies port 8090, run `docker compose -f compose.demo.yaml down` from its source folder before starting the combined project. To switch the other way, stop the combined project with **Ctrl+C** and `docker compose down`.

If another application uses port 8090, set `$env:DEMO_PORT=8091` in PowerShell or `export DEMO_PORT=8091` in a POSIX shell before startup. Then open [port 8091](http://127.0.0.1:8091/) directly. Use `BILLING_PORT` to change the regular API port.

## Connection status

The live page creates a disposable warehouse automatically. **Live · PostgreSQL** (green dot on a phone) means the local demo session is connected. The controller runs billing commands and sends payment requests to private Laravel workers. It needs no credentials and never calls the regular API on port 8000.

The visible live page checks its session every 15 seconds while idle and on return from the offline view. This read-only check does not keep a session alive. It does not test every payment worker. **Demo unreachable** means the last check failed. Check Docker and the port. **Session expired** means the warehouse is gone or has been idle for 30 minutes. Use **Restart** to begin again. **Database off** and **Service off** in the control panel are deliberate exercises for that session.

Double-clicking the HTML file makes no network requests. **Live demo** checks `http://127.0.0.1:8090/ready` once, without credentials or warehouse data. If the controller identifies itself and can reach PostgreSQL, the same tab opens the locally served HTML. It creates a fresh session and sends actions to the controller. Offline changes stay separate.

If the check fails or takes over four seconds, the file shows the Docker command. Choose **Try again** after startup or **Continue offline** to keep your place. The file cannot start Docker. If your browser blocks requests from local files, open [the local demo](http://127.0.0.1:8090/) directly. For a custom port, use the matching address.

## Offline walkthrough

The first switch from the live page loads the recorded tour. If it takes a while, choose **Back to live demo** or press **Esc** to cancel and try again. Once the tour opens, **Live demo** returns to the same warehouse. Switching back resumes your tour.

Choose **Offline demo** in the [live demo](http://127.0.0.1:8090/), open [demo/index.html](../demo/index.html) from the extracted project or [download the single HTML file](https://github.com/VulkanVX/warehouse-billing/releases/latest/download/warehouse-billing-demo.html). Opening the file offline needs no Docker. Live execution requires the [source project and local containers](#start).

**Short tour** and **Full tour** replay 12 and 61 recorded steps. Select a numbered action icon on the progress bar to jump or click a table row to highlight its changes. **Next** walks through the parts of a step before moving on. **Simulation** runs a local JavaScript model.

The same icons identify actions across all modes. When the timeline is wider than the screen, drag the scrollbar beneath the icons or swipe sideways to browse without changing the selected step. In a tour, the solid line shows your progress. A small red cross marks a failed or declined action once its result is shown. Dashed icons in a guided situation show upcoming actions. Select **Next** to run them.

## Decisions and Why

The [decision guide](http://127.0.0.1:8090/#decisions) works in the live demo and directly in `demo/index.html`. Use **Decisions** to browse the seven topics, search across explanations and alternatives, or jump to **100-wallet limit**, **Lock waits**, **Lost reply** or **10,000 payments**. Recorded evidence describes earlier controlled tests or shared-host trials. Current measurements appear in the live inspector and load results.

**Why** opens the decision for the current tour step, situation or playground action. Choose a related explanation, or use the topic menu to return to all decisions. In the offline file a step link opens the relevant point in the full tour. Inside **Inspect backend** and **High load**, the explanation opens above the current view. Escape closes the explanation and leaves the underlying trace or active job open.

## Five-minute review

| What to try | What to check in Inspect backend |
|---|---|
| Bill now → Add money for Mantas (€30) | Three invoices issued. €47 collected immediately. The €30 credit then covers the outstanding €80 with the existing €50. Look for the wallet lock, two journal entries, receipt and commit. |
| Send again | Same response, no second credit or debit. The SQL timeline reads the receipt under the client lock. |
| Situations → When PostgreSQL commits but the API returns 503 → Next twice | The transaction really commits. A demo hook then injects a lost acknowledgement. The caller sees 503 while the database shows a saved 200. Next replays it without another wallet entry. |
| Restart → Crash next save → Add money | PostgreSQL terminates the current writer on insert. Compare the unchanged rows with the committed 503 example. Send again recovers the payment. |
| Restart → select Austėja → enter 80 → 2 charges at once | Two private HTTP workers use different keys. The controller holds the wallet while both reach PostgreSQL and reports the observed waiter count. One 200, one 409, €20 left. |
| Restart → Lock Mantas → Next Monday → unlock → +5 min | Ready clients commit first. The weekly checkpoint lists the skipped client. The next check processes that client. |
| Custom… → GET → /clients/2 | Inspect the live response and the SQL for its consistent snapshot. Try POST with raw JSON `{"amount":1,"amount":2}` to see repeated keys rejected. |

Back and Next inspect stored snapshots. A new action runs against the latest state. **Request** shows the request and outcome. **Inspect backend** adds the actual Laravel action, timed queries, transaction events and changed records. Toggle **Execution details** with a click, Enter or Space. Each query expands independently to show its SQL. Placeholders remain unexpanded. For large changes the comparison lists up to six examples per table. The tables below show the full session data with paging.

## What runs

**Both services execute the same Laravel payment and billing code.** The downloaded HTML checks this computer's loopback address, so open it on the machine running Docker. Once connected, its live controls use the demo controller on port 8090. The regular API on 8000 can be stopped without interrupting the demo.

| Action | Shared implementation | How the demo runs it |
|---|---|---|
| Read a wallet, top up or charge | [Laravel routes](../routes/api.php) and [client controller](../app/Http/ClientController.php) | The [regular server](../public/index.php) and [private demo workers](../demo/api.php) load the same [HTTP bootstrap](../bootstrap/http.php). The demo records the HTTP exchange and SQL in its own session. |
| Generate invoices and reconcile | The same Artisan commands, including [invoices:generate](../app/Console/Commands/GenerateInvoices.php) | [Playground](../demo/Playground.php) calls Artisan. The [weekly load test](../demo/WeeklyDemo.php) runs the due command on a separate disk-backed database. |

To see the isolation, open [regular client 2](http://127.0.0.1:8000/clients/2). In the live demo, click **Bill now → Add money → Inspect backend**. The demo shows Mantas's €80 invoice paid. Refresh the regular client response. The demo leaves that wallet and its invoices unchanged.

- [The same HTML](../demo/index.html) opens directly in offline mode or connects to [the local controller](../demo/router.php) when served by the demo stack. From the live page, **Offline demo** loads the recorded view once inside the current tab. **Live demo** returns to the same warehouse. This preserves the live session on a switch and keeps the browser simulation separate. Reloading the page starts over. The archived test and source views refer to v1.0.
- Sample customers, order changes and deliberate balance edits are demo fixtures. Tracing, a controlled scheduler clock and injected faults affect the demonstration. Its timings include instrumentation.
- Each completed action reads the session's PostgreSQL tables again. The action time covers execution on the demo server before that readback. Individual HTTP times include the internal round trip and lock waits. Query times come from Laravel's successful query events. They exclude failed statements and do not have to add up to elapsed time. The trace is diagnostic and adds overhead. Use [the benchmark](benchmark.md) for performance measurements.
- The scheduler clock is a controlled Vilnius time. A jump asks the real weekly command once at its destination. PostgreSQL still timestamps records using its own clock. Service off pauses dispatch. Database off directs new application connections to a missing database. Lock recreates a real row lock during each action. Lose next reply hides a returned response from the simulated caller. The separate post-commit example injects an error at the application boundary. Neither reproduces packet loss on a network.
- The playground normally uses two private payment workers. **High load** has a fixed weekly workload and three shorter payment scenarios. Each uses four concurrent HTTP streams. The **Offline demo → Simulation → High load** examples run in the browser.

## What the milliseconds mean

| Label | Interval |
|---|---|
| Browser round trip | Calling the demo controller through reading and parsing its reply. Includes transport and snapshot readback. Excludes painting the page. |
| Server action | Executing an action in the PHP controller after opening its observer connection. Ends before reading back the tables. This is the number beside the title. |
| HTTP round trip | One payment or read from the controller through the private HTTP worker and back. Includes Laravel startup, database connection, waiting, execution and receiving the response. |
| Laravel after boot | Request handling inside the worker after framework bootstrap, including route dispatch. |
| Logged SQL | Sum of successful query events in that worker. Excludes connection setup, failed statements and commit confirmation. |

These intervals overlap. A cold first request may take longer. The interactive two-charge test deliberately adds lock contention. A 503 alone does not establish whether money moved. Compare the receipt and journal before replaying.

## Weekly billing with 10,000 payments

Choose **High load → Weekly billing · 10,000 payments**. The first button starts the entire workload. It ignores the size controls for the shorter scenarios. Allow several minutes and several GiB of free space in Docker's Linux storage. There is no separate benchmark install. The demo image adds a PostgreSQL client for the shared SQL scripts.

1. **Loading orders.** A separate PostgreSQL 17 instance uses a named Docker volume. The runner creates a private database, checks durability settings, migrates it, removes the fresh installation's completed-week marker and loads the [benchmark fixture](../scripts/weekly-seed.sql). The counter reads committed order IDs in this consecutively numbered database. The last chunk is followed by statistics and a checkpoint.
2. **Billing and payments.** The runner executes `php artisan invoices:generate --if-due --json` using real time. It scans up to 500 candidates at a time and commits groups of up to 100 wallets, just like the scheduler. Once the weekly lock is held and the first invoices are paid, four private workers process 5,000 keyed one-cent charges and 5,000 keyed one-cent top-ups. The browser reads progress. Closing the dialog requests cancellation. A stopped run never earns a verification mark.
3. **Backend request breakdown.** Expand a top-up or charge while the counters advance. Each example comes from an actual payment after that stream's first request. The wallet line uses its committed ledger entry, so it remains correct if an invoice is paid later. Expand individual SQL statements. The slowest request includes cold starts. Once billing finishes, expand **Weekly command** for the returned JSON.
4. **Reconciling records.** The last response must arrive while the weekly command still holds its advisory lock. The runner checks every body against the saved receipt, executes [per-wallet, invoice, ledger and checkpoint assertions](../scripts/weekly-verify.sql), reconciles and repeats the due check. It requires the second command to do no work. Expect 150,000 paid invoices, €600,000.00 collected, 10,000 payment entries in addition to openings and settlements, and €2,400,000.00 left across wallets.

The four weekly workers start on demand and share [the HTTP bootstrap](../bootstrap/http.php), Laravel routes, payment logic and [connection reset](../app/Http/HttpPostgresConnector.php) with the regular service. They use a private configuration cache for that run only. The two ordinary workers remain available for other tabs. They can switch between playground databases and do not retain connections. The two kinds of load share a queue, so at most one large job runs at once.

The weekly panel times individual private HTTP requests, the payment window and the weekly command separately. Percentiles use nearest rank. Server elapsed starts when the job acquires its slot and includes preparation and cleanup. The browser clock includes queueing and polling delays. The weekly command time includes process observation at roughly 300 ms intervals. These intervals overlap. Tracing, private ports and the PHP load driver affect latency. Use the [standalone benchmark](weekly-benchmark.md) for before-and-after comparisons through Docker's published API port and for the database restart test.

The wallet limit comes from [WeeklyRun](../app/Billing/WeeklyRun.php). **Longest payment lock query** is the maximum elapsed time for a payment's `SELECT … FOR NO KEY UPDATE` across the measured requests. It includes query execution and any time spent waiting for a wallet. **Slowest request** measures the full HTTP exchange and may identify a different payment, for example during worker startup. The offline simulator also groups weekly writes by 100. Its recorded tours and archived source still describe the original release.

## Short payment scenarios

Select a count, then click a scenario. Each run creates a separate database with 100 wallets of €100 each. **Mixed payments** balances one-cent top-ups and charges. **Duplicate requests** sends each top-up twice concurrently with the same key. **One busy wallet** concentrates all one-cent charges on a single wallet. At 10,000 requests this spends the wallet's exact €100. The limit is four concurrent requests in all three scenarios. Each payment still has its own transaction.

### Why two workers normally and four during load

The two standing workers are enough to demonstrate concurrent charges. Keeping extra PHP servers running between tests would consume memory without serving ordinary requests. [LoadWorkers](../demo/LoadWorkers.php) starts two additional loopback listeners for the active run. It waits for readiness, then closes both on completion, cancellation or failure. Linux also signals these processes if the runner dies. The controller and short-lived coordinator are separate from the four HTTP workers. The regular service and scheduler configuration are unchanged.

The choice follows a three-round experiment on a shared 32-logical-CPU Linux host with the same 10,000 mixed requests per round. Two active workers took a median 43.52 s, four took 28.11 s and eight took 19.98 s. Corresponding pooled p99 latencies were 12.93, 15.99 and 79.17 ms. Four improved throughput with a smaller tail latency increase. The eight-worker test had a 253 ms outlier. More concurrency can also increase database connections and contention. Treat the results as host-specific. See the [experiment procedure](#reproducing-the-demo-measurements).

Other runs wait using a PostgreSQL advisory lock in the demo maintenance database. Cancelling a waiting run posts no payments. Ordinary sessions remain usable and share the first two workers. The short scenarios show per-worker request counts from the actual destination ports. A 10,000-request run should show 2,500 for each. The older browser-driven batch endpoint retains the two-worker behavior for older clients.

### Dispatch and verification

- Previously the browser initiated each batch of 100. A slow connection delayed the start of the next batch 99 times during a 10,000-request run. Now a single start request creates a fresh database and launches a short-lived [PHP runner](../demo/run-load.php) inside the Linux demo container. The runner sends groups of four in batches of 100 without waiting for the browser. A checkpoint never combines payments into a shared transaction.
- The runner writes its latest confirmed checkpoint to a row in the disposable PostgreSQL instance. The browser reads it 350 ms after the previous progress reply. A slow or background tab may skip checkpoints. Reading progress never schedules work. The final response includes every measured latency and the single slowest request with its full HTTP and SQL breakdown. This bounds display work and leaves ordinary playground history unchanged. Older open tabs can finish with the previous batch endpoint. Open a fresh tab for the server loop.
- All workers use the existing Laravel routes. Charges keep the wallet lock, balance update, journal entry and commit. The update and debit already share a SQL statement. Keyed requests keep their receipt in that transaction. The controller checks the HTTP status against the server trace and compares the two response bodies in each duplicate pair.
- The controller negotiates compression with compatible browsers to reduce repeated SQL and snapshot text in transit. Compression costs CPU and occurs outside the payment timer. PHP server flags were left unchanged. In a separate warm comparison of 80 keyed top-ups per configuration, forcing OPcache and disabling timestamp checks moved median internal HTTP latency from 9.45 to 9.35 ms. The built-in web server already cached code. The small difference did not justify changing invalidation behavior.
- Each batch checks wallet entry and receipt counts and the balance sum. Completion also runs the reconciliation SQL. The entry count excludes opening balances. **Stop after batch** requests cancellation. The worker checks that flag between batches, so more work can finish while the signal travels. A stopped run is partial and unverified. Closing the dialog requests the same stop. If the browser disappears entirely, work can continue up to the selected count. On the next controller request after 30 minutes idle, abandoned sessions are reclaimed.
- Each poll reads a complete snapshot of the latest checkpoint. A worker exception or a checkpoint more than 60 seconds old reports failure. The browser never treats partial results as reconciled. The worker has no automatic restart or resume. New tests start in a fresh database.
- Percentiles use the nearest rank across all internal HTTP requests, including slow calls. **Active server** sums the group dispatch intervals. **Server loop** includes the batch checks, intermediate progress updates and final reconciliation. **Browser elapsed** also covers database creation, queue time, worker startup and shutdown, network delays and the final progress check, ending before database cleanup. These times overlap. The separate [benchmark](benchmark.md) measures payments during concurrent billing. This interactive test does not run billing in the background.

### Reproducing the demo measurements

1. Start a fresh demo. Open **High load → 10,000 → Mixed payments**. The expected result is 2,500 responses from each of four workers, 10,000 distinct receipts, 10,000 payment entries and a combined €10,000 balance after reconciliation. Expand the slowest request to see the HTTP response and SQL timings. Stop after a batch to inspect a partial run without claiming full verification.
2. To measure a single charge, start from the example customers and select Austėja. Use €0.01 and press Charge once per new intent. Inspect the browser and HTTP timings separately. Send again would measure replay. A cold first call should be reported separately from steady-state measurements.
3. To compare PHP cache settings, run two private Compose projects on the same host. In the second copy only, add `-d opcache.enable_cli=1 -d opcache.validate_timestamps=0` to the three server commands in `demo/start.sh`. Start fresh sessions. Alternate one-cent top-ups on customer 1 with unique keys, 10 warmups followed by 80 measured per build. Compare nearest-rank percentiles and reconcile both. The single-request times include instrumentation. Host load, storage and connectivity change results.

4. To reproduce the sizing decision, use the separate `Payment-capacity.zip` experiment package with its pinned source at `db6ba3c`. It starts eight private listeners and varies the number actively serving a group. Its three mixed rounds rotate concurrency in the order 2/4/8, 8/2/4, then 4/8/2. Compare median server loop durations and pool per-request samples by worker count. That experiment isolates concurrency. The shipped demo starts only the workers it needs and includes their startup in browser elapsed time.

## Isolation and cleanup

The combined project publishes the demo controller on IPv4 loopback port 8090 and the regular API on loopback port 8000. The regular service and demo use separate Docker networks and separate PostgreSQL instances. The demo has one temporary playground instance and one disk-backed weekly instance. None of the three databases publishes a port. The demo's private PHP workers listen only inside its container. Demo resets leave regular wallets, receipts and the application key intact.

Each playground tab receives a random in-memory session identifier and a separate database cloned from a migrated template. The controller checks host, origin and JSON media type. **Restart** replaces this tab's database. **End session** drops it. The limit is **12 active sessions**, including queued and running load tests. A tab with an active load uses two slots. Idle sessions expire after 30 minutes on the next action. Closing a tab requests cleanup, which can be missed if the browser exits abruptly.

The weekly database is dropped on completion, failure or cancellation. If the demo container is killed, the next weekly run removes abandoned weekly fixtures. The dedicated volume can retain PostgreSQL files and write-ahead logs.

Press **Ctrl+C** in the foreground terminal, then run `docker compose down`. This preserves named volumes, including the regular database and application key. Playground sessions are temporary. If you launched the [standalone demo](#startup-options), use `docker compose -f compose.demo.yaml down` instead.

Keep both interfaces on a trusted local machine with fictitious data. They have no user authentication and the demo intentionally permits fault injection. No hosted service is provisioned.
