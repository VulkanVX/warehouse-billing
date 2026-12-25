# Billing decisions

On a fresh [local demo](../README.md#live-demo), select [Decisions](http://127.0.0.1:8090/#decisions) in the header. During an offline tour, **Why** opens the explanation for the current step. The rules below also apply to the regular API.

Open [What is TPE? → TPE decisions](http://127.0.0.1:8090/#tpe-decisions) for the engine comparison. The [weekly TPE comparison](weekly-tpe.md) explains indexed order linking, scheduler ownership, payment latency and the costs of extra workers. The [comparison demo](demo.md#connection-status) switches between separate warehouses. The gateway has no payment retry logic.

## What happens when money runs out

Choose **Bill now**. Mantas has €50 in his wallet and an €80 invoice. The full €50 remains available. Add €30 and inspect the ledger. A €30 credit and an €80 payment commit together, leaving €0. The response includes the paid invoice ID in `settled_invoice_ids`.

| Decision | Why | Alternative considered | Trade-off |
|---|---|---|---|
| Issue the full invoice and leave it open when the balance falls short. | Arrived goods create a visible debt. | Skip the invoice, collect part, or allow a negative balance. | The warehouse must track open debt. Partial payments would need a remaining amount and an overdraft would extend credit. |
| Settle affordable invoices during each [top-up](../app/Accounts/TopUp.php). | Customers can clear debt as soon as they add funds. | Wait until the next weekly run. | A top-up can do extra work and return less available money than the amount just added. |
| [Pay oldest first](../app/Billing/SettleOpenInvoices.php), ordered by issue time and then ID. Stop at the first shortfall. | Smaller invoices cannot keep overtaking an older one. | Pay any invoice that fits. | A €10 invoice stays open behind an €80 invoice even when €50 is available. |
| An open invoice leaves the wallet available for a [manual charge](../app/Accounts/Charge.php). | A charge checks the customer's current balance. | Reserve funds for debt or block charges until debt clears. | A charge can delay settlement. An unaffordable charge returns HTTP 409 with the shortfall. |

## Which orders belong on an invoice

| Decision | Why | Alternative considered | Trade-off |
|---|---|---|---|
| Group all eligible arrived orders for a client into one invoice per billing pass. | The [issuance query](../app/Billing/IssueInvoice.php) locks, sums and links the same rows. Already linked orders are ineligible on retry. | Issue one invoice per order. | One large client can hold a lock longer. An order marked as a problem waits until it arrives and a later pass picks it up. |
| Use Monday at 08:00 in Vilnius as the weekly due time. | This scheduling assumption gives a predictable local time across daylight-saving changes. | Run at a fixed UTC hour. | The UTC hour varies by season. Change the rule in [WeeklyRun](../app/Billing/WeeklyRun.php). |
| [Check every five minutes](../routes/console.php) for the latest run still due. | Downtime at 08:00 delays billing without losing a week's work. | Schedule a single attempt each Monday. | The checks read a small checkpoint. Several missed weeks produce one catch-up scan. Historical cutoffs would require arrival timestamps. |

## How payments stay consistent

| Decision | Why | Alternative considered | Trade-off |
|---|---|---|---|
| [Store whole cents](../app/Shared/EurAmount.php) and return decimal strings. | Every permitted cent has an exact representation. | Binary floating point. | The API validates precision and rejects amounts beyond its integer range. |
| [Lock wallets](../app/Shared/ClientTransaction.php) in client ID order before writing. | Two €80 charges on €100 cannot both succeed. | Read a balance, then write it without a lock or version check. | Writers to the same wallet can wait. A payment uses a fresh statement snapshot after acquiring the lock. |
| Scan 500 candidates at a time. Commit up to 100 wallets per scheduled transaction and 500 per manual transaction. | Smaller scheduled groups release locks sooner during payment traffic. Manual runs keep the existing limit. | Use 500 for both paths or commit each client separately. | More commits can lengthen the weekly job. A single wallet and its orders stay together. [Measured trade-offs](weekly-benchmark.md#weekly-transaction-size) |
| Use PostgreSQL statements and [database constraints and triggers](../database/warehouse.sql). | The database checks invoice links and totals even for external imports. | Rely on application checks and individual ORM updates. | The queries depend on PostgreSQL and the triggers require maintenance. |
| Record each balance change in [the wallet journal](../app/Wallet/WalletWriter.php). | [Reconciliation](../database/reconcile.sql) compares the balance against its history and invoices against orders and payments. | Store only the latest balance. | Extra rows take space. Reconciliation reports discrepancies for investigation. |
| Keep `Idempotency-Key` optional. Save each keyed result, including a business decline, in the same transaction. | A caller can retrieve the [original receipt](../app/Accounts/AccountWrite.php) after a lost reply. | Require keys on every write or infer duplicates from equal amounts. | Existing unkeyed callers remain compatible. They must investigate uncertain results. Receipts currently have no expiry. |

## Why the demo and service work this way

**The live demo runs the service's own Laravel payment handlers and billing commands.** Open the HTML on the computer running Docker. [Compare the two entry points](demo.md#what-runs) and try billing a demo wallet while viewing the same customer ID in the regular API.

These are highlights from the searchable guide in both HTML modes. The guide labels recorded evidence separately from current execution. Timing comparisons used a shared host and distinct workloads. Each row describes the trade-off for its own experiment.

| Decision | Why | Alternative considered | Cost or observation |
|---|---|---|---|
| Launch the regular API and both live demos with [one Compose command](demo.md#start). | Reviewers can switch between two stacks on 8090 and try the persistent API on 8000. Separate Docker networks and PostgreSQL instances isolate sample data. | Require multiple launches or connect the demo to the regular database. | Compose `include` needs 2.20.0 or later. Seven demo containers use resources even when idle. The 10,000-payment workload starts on demand. [Service-only startup](demo.md#startup-options) avoids the idle cost. |
| Run the same code in private workers on the demo network. | Reviewers can observe real commits, retries and lock waits without risking service data. | Point the demo at port 8000 or maintain a second PHP implementation. | Extra workers and isolated PostgreSQL instances use memory. Tracing adds overhead. Demo-only controls can change timing or deliberately trigger failures. |
| Use the same action icons across the HTML views. | Reviewers can follow a top-up, replay or charge from a recorded example into a live transaction. | Use separate visual conventions for each mode. | The mode label still matters. The tours replay v1.0 data, Simulation runs JavaScript and Live demo executes PHP and SQL. |
| Keep both views in the same tab and load the offline view on first use. | Switching views preserves the live warehouse and recorded step independently. | Open a second tab or reload the controller on each switch. | The first switch loads a second copy of the interface. An idle warehouse can expire. |
| [Check the local connection](demo.md#connection-status) when the reviewer clicks **Live demo**, then open the local controller in the same tab. | The file works offline until the reviewer requests live execution. One click is enough when Docker is ready. | Check on page load or require a separate check and a second click. | Each probe waits up to four seconds. Browsers can block checks from files, so the instructions include a direct link. A visible live page checks its session and stack readiness roughly every four seconds. |
| Keep the controller on loopback and use separate databases. | A reset or injected failure must leave other sessions and real data alone. | Share one database across reviewers. | Cloning and lifecycle management use resources. Each controller admits up to 12 sessions, including load jobs. |
| Show expandable [request and SQL traces](demo.md#what-the-milliseconds-mean). | Reviewers can see the write, lock, receipt and transaction outcome. | Show only the response or always display every query. | Diagnostic capture adds work. Gzip reduced the response bodies for 32 earlier charges from 287,107 to 52,374 bytes. |
| Drive load from PHP and poll for progress. | Slow browser requests should not delay each batch. | Use the browser to dispatch 100 batches. | Cancellation and cleanup are explicit. In a two-worker trial the 10,000-request browser time fell from 120.30 to 41.53 s. |
| Use four streams during load. | Allow independent payments to overlap while keeping idle costs low. | Keep extra workers running, or use eight for more throughput. | [Two, four and eight workers](demo.md#why-two-workers-normally-and-four-during-load) had pooled p99 of 12.93, 15.99 and 79.17 ms in the short test. |
| Verify 10,000 real HTTP payments inside one due weekly run on disk. | Exercise actual contention and durable writes. | Time a simulation or separate the payment and billing workloads. | Six million orders need disk space. The runner checks overlap, every receipt, order links, balances and an idle second due check. |
| Reuse reset database connections in fixed HTTP workers, cache configuration privately and probe the open-invoice index. | Remove repeated setup and empty settlement work. | Reuse sessions without resetting them or always run full settlement. | Idle connections use database slots, credentials require worker replacement and indebted clients need an extra lookup. [Earlier API comparison](weekly-benchmark.md#earlier-http-optimization-at-500-wallets) measured 37.24 → 9.68 s for 10,000 payments. |
| Commit scheduled work in smaller groups and measure the longest wallet query. | A payment can wait on a billing transaction. The slowest HTTP request may have a different cause. | Shorten lock timeouts, skip locks, or leave all 500 wallets locked. | [Two runs per version](weekly-benchmark.md#weekly-transaction-size) gave p99.9 of 128.38 → 9.87 ms and mean billing time of 51.99 → 58.63 s. The separate browser trial had a longer payment window and higher median. |
| Guard weekly completion with the original session and replay keyed outcomes after uncertain commits. | A lost connection can leave some work committed. | Close a week on a replacement connection or blindly retry an unknown write. | Recovery may scan again. Unkeyed payments require investigation. [Recovery checks](verification.md#what-the-tests-cover) exercise both cases. |
| Run the same local CI entry point as the public GitHub workflow. | Keep verification reproducible when a hosted job cannot start. | Depend solely on hosted execution or a paid runner. | Local checks take Docker resources. A successful local run cannot establish a hosted pass. |

## What to verify

- [Run both payment examples](operations.md#api-examples) and repeat a keyed request. A changed amount or operation with the same client and key returns HTTP 409.
- [Inspect a lost confirmation and two concurrent charges](demo.md#five-minute-review). A 503 alone cannot tell the caller whether a payment committed.
- [Read the recovery rules](operations.md#when-something-goes-wrong) and [automated checks](verification.md#what-the-tests-cover).
- [Integration options](integrations.md) cover Equinox WMS, Montonio, Swedbank and accounting. External payments, refunds, tax documents and production access control remain outside this exercise.
