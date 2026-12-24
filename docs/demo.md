# Local demonstration

## Start

In the extracted repository, with Docker running in Linux container mode, run `docker compose -f compose.demo.yaml up --build --wait`. Open [127.0.0.1:8090](http://127.0.0.1:8090/). The first build uses the same Dockerfile and Composer lock as the service. There are no provider accounts, API tokens or separate local PHP installations to configure.

If port 8090 is busy, set `$env:DEMO_PORT=8091` in PowerShell or `export DEMO_PORT=8091` in a POSIX shell before starting. Use that port in the URL. For startup issues, run `docker compose -f compose.demo.yaml logs --tail 60`.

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

- The released HTML already had a switch for live execution, with a browser engine and hooks for a separate controller. [The same HTML](../demo/index.html) now opens directly in offline mode or connects to [the local controller](../demo/router.php) when served by the demo stack. Live mode uses the interactive playground. Its guided situations execute on demand. **Offline tours** opens the original recorded walkthroughs in another tab. The archived test and source views refer to v1.0.
- Payments use HTTP inside the demo container, through Laravel's HTTP kernel and the existing routes. Billing and reconciliation use Laravel's Artisan dispatcher. Orders, test customers and deliberate balance edits are database fixtures. They are outside the billing API.
- Each completed action reads the session's PostgreSQL tables again. The action time covers execution on the demo server before that readback. Individual HTTP times include the internal round trip and lock waits. Query times come from Laravel's successful query events. They exclude failed statements and do not have to add up to elapsed time. The trace is diagnostic and adds overhead. Use [the benchmark](benchmark.md) for performance measurements.
- The scheduler clock is a controlled Vilnius time. A jump asks the real weekly command once at its destination. PostgreSQL still timestamps records using its own clock. Service off pauses dispatch. Database off directs new application connections to a missing database. Lock recreates a real row lock during each action. Lose next reply hides a returned response from the simulated caller. The separate post-commit example injects an error at the application boundary. Neither reproduces packet loss on a network.
- **High load** runs 100, 1,000 or 10,000 real HTTP requests using two private workers. Larger synthetic examples remain available under **Offline tours → Simulation → High load**.

## What the milliseconds mean

| Label | Interval |
|---|---|
| Browser round trip | Calling the demo controller through reading and parsing its reply. Includes transport and snapshot readback. Excludes painting the page. |
| Server action | Executing an action in the PHP controller after opening its observer connection. Ends before reading back the tables. This is the number beside the title. |
| HTTP round trip | One payment or read from the controller through the private HTTP worker and back. Includes Laravel startup, database connection, waiting, execution and receiving the response. |
| Laravel after boot | Request handling inside the worker after framework bootstrap, including route dispatch. |
| Logged SQL | Sum of successful query events in that worker. Excludes connection setup, failed statements and commit confirmation. |

These intervals overlap. A cold first request may take longer. The interactive two-charge test deliberately adds lock contention. A 503 alone does not establish whether money moved. Compare the receipt and journal before replaying.

## High load and optimization decisions

Select a count, then click a scenario. Each run creates a separate database with 100 wallets of €100 each. **Mixed payments** balances one-cent top-ups and charges. **Duplicate requests** sends each top-up twice concurrently with the same key. **One busy wallet** concentrates all one-cent charges on a single wallet. At 10,000 requests this spends the wallet's exact €100. Requests are sent in pairs. A request count is not a concurrency level.

- Previously the browser initiated each batch of 100. A slow connection delayed the start of the next batch 99 times during a 10,000-request run. Now a single start request creates a fresh database and launches a short-lived [PHP runner](../demo/run-load.php) inside the Linux demo container. The runner sends the same paired requests in batches of 100 without waiting for the browser. This costs one extra PHP process and a database connection per run, with no standing queue service. Different runs share the two HTTP workers, so run comparisons one at a time.
- The runner writes its latest confirmed checkpoint to a row in the disposable PostgreSQL instance. The browser reads it 350 ms after the previous progress reply. A slow or background tab may skip checkpoints. Reading progress never schedules work. The final response includes every measured latency and the single slowest request with its full HTTP and SQL breakdown. This bounds display work and leaves ordinary playground history unchanged. Older open tabs can finish with the previous batch endpoint. Open a fresh tab for the server loop.
- Both workers use the existing Laravel routes. Charges keep the wallet lock, balance update, journal entry and commit. The update and debit already share a SQL statement. Keyed requests keep their receipt in that transaction. Skipping any of this in the load test would change the work being measured.
- The controller negotiates compression with compatible browsers to reduce repeated SQL and snapshot text in transit. Compression costs CPU and occurs outside the payment timer. PHP server flags were left unchanged. In a separate warm comparison of 80 keyed top-ups per configuration, forcing OPcache and disabling timestamp checks moved median internal HTTP latency from 9.45 to 9.35 ms. The built-in web server already cached code. The small difference did not justify changing invalidation behavior.
- Each batch checks wallet entry and receipt counts and the balance sum. Completion also runs the reconciliation SQL. The entry count excludes opening balances. **Stop after batch** requests cancellation. The worker checks that flag between batches, so more work can finish while the signal travels. A stopped run is partial and unverified. Closing the dialog requests the same stop. If the browser disappears entirely, work can continue up to the selected count. On the next controller request after 30 minutes idle, abandoned sessions are reclaimed.
- Each poll reads a complete snapshot of the latest checkpoint. A worker exception or a checkpoint more than 60 seconds old reports failure. The browser never treats partial results as reconciled. The worker has no automatic restart or resume. New tests start in a fresh database.
- Percentiles use the nearest rank across all internal HTTP requests, including slow calls. **Active server** sums the paired dispatch intervals. **Server loop** includes the batch checks, intermediate progress updates and final reconciliation. **Browser elapsed** also covers database creation, worker startup, network delays and the final progress check, ending before cleanup. These times overlap. The separate [benchmark](benchmark.md) measures payments during concurrent billing. This interactive test does not run billing in the background.

### Reproducing the demo measurements

1. Start a fresh demo. Open **High load → 10,000 → Mixed payments**. The expected result is 10,000 distinct receipts, 10,000 payment entries and a combined €10,000 balance after reconciliation. Expand the slowest request to see the HTTP response and SQL timings. Stop after a batch to inspect a partial run without claiming full verification.
2. To measure a single charge, start from the example customers and select Austėja. Use €0.01 and press Charge once per new intent. Inspect the browser and HTTP timings separately. Send again would measure replay. A cold first call should be reported separately from steady-state measurements.
3. To compare PHP cache settings, run two private Compose projects on the same host. In the second copy only, add `-d opcache.enable_cli=1 -d opcache.validate_timestamps=0` to the three server commands in `demo/start.sh`. Start fresh sessions. Alternate one-cent top-ups on customer 1 with unique keys, 10 warmups followed by 80 measured per build. Compare nearest-rank percentiles and reconcile both. The single-request times include instrumentation. Host load, storage and connectivity change results.

## Isolation and cleanup

Only the controller port is mapped, on IPv4 loopback. The PHP API listens on loopback **inside** that container. PostgreSQL has no published port. The demo has its own Compose project and temporary database storage. It never uses the regular service's volumes. No Docker socket or production connection settings are needed.

Each tab receives a random in-memory session identifier and a separate database cloned from a migrated template. The controller checks host, origin and JSON media type. Restart replaces this tab's database. The menu's End session drops it. Idle sessions expire after 30 minutes on the next action. Up to 12 tabs may be active. A browser close attempts cleanup, which can be missed if the browser exits abruptly.

Run `docker compose -f compose.demo.yaml down` to remove the demo stack and discard all sessions. Stopping the temporary database also clears its contents. Keep the demo on a trusted local machine with fictitious data. It has no user authentication and intentionally permits fault injection. A public deployment would need separate access controls, resource limits and a hosting budget. No hosted service is provisioned.
