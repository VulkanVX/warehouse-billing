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

Back and Next inspect stored snapshots. A new action runs against the latest state. **Request** shows the request and outcome. **Inspect backend** adds the actual Laravel action, timed queries, transaction events and changed records. Expand a query to read the SQL. Placeholders remain unexpanded. For large changes the comparison lists up to six examples per table. The tables below show the full session data with paging.

## What runs

- The released HTML already had a switch for live execution, with a browser engine and hooks for a separate controller. [The same HTML](../demo/index.html) now opens directly in offline mode or connects to [the local controller](../demo/router.php) when served by the demo stack. Live mode uses the interactive playground. Its guided situations execute on demand. **Offline tours** opens the original recorded walkthroughs in another tab. The archived test and source views refer to v1.0.
- Payments use HTTP inside the demo container, through Laravel's HTTP kernel and the existing routes. Billing and reconciliation use Laravel's Artisan dispatcher. Orders, test customers and deliberate balance edits are database fixtures. They are outside the billing API.
- Each completed action reads the session's PostgreSQL tables again. The action time covers execution on the demo server before that readback. Individual HTTP times include the internal round trip and lock waits. Query times come from Laravel's successful query events. They exclude failed statements and do not have to add up to elapsed time. The trace is diagnostic and adds overhead. Use [the benchmark](benchmark.md) for performance measurements.
- The scheduler clock is a controlled Vilnius time. A jump asks the real weekly command once at its destination. PostgreSQL still timestamps records using its own clock. Service off pauses dispatch. Database off directs new application connections to a missing database. Lock recreates a real row lock during each action. Lose next reply hides a returned response from the simulated caller. The separate post-commit example injects an error at the application boundary. Neither reproduces packet loss on a network.
- The large synthetic load controls remain offline. The live controller is deliberately for small fixtures and reads full snapshots. The single controller serializes control actions, while the paired charges use simultaneous HTTP workers.

## Isolation and cleanup

Only the controller port is mapped, on IPv4 loopback. The PHP API listens on loopback **inside** that container. PostgreSQL has no published port. The demo has its own Compose project and temporary database storage. It never uses the regular service's volumes. No Docker socket or production connection settings are needed.

Each tab receives a random in-memory session identifier and a separate database cloned from a migrated template. The controller checks host, origin and JSON media type. Restart replaces this tab's database. The menu's End session drops it. Idle sessions expire after 30 minutes on the next action. Up to 12 tabs may be active. A browser close attempts cleanup, which can be missed if the browser exits abruptly.

Run `docker compose -f compose.demo.yaml down` to remove the demo stack and discard all sessions. Stopping the temporary database also clears its contents. Keep the demo on a trusted local machine with fictitious data. It has no user authentication and intentionally permits fault injection. A public deployment would need separate access controls, resource limits and a hosting budget. No hosted service is provisioned.
