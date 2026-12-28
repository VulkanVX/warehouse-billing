# Billing decisions

[Start here](../../agents/README.md) · [Payment rules](#how-payments-stay-consistent) · [TPE](#what-tpe-changes) · [Weekly billing](#weekly-billing) · [Measured trade-offs](#what-costs-more)

**Theoretical Performance Engine (TPE)** is the optimized deployment of this Laravel and PostgreSQL service. The question behind it was how much work one machine could avoid while still durably committing each payment and recovering an interrupted billing run. [Traditional](../../stacks/traditional/) and [TPE](../../stacks/tpe/) are complete standalone services. The root command starts the Traditional API and both demos. [Review the code diff](../../demo/index.html#engine-diff) to see which files change. The two live controllers use separate workers, databases and settlements.

On a six-million-order fixture, the [comparison](../../demo/index.html#comparison) measured **57.90 → 15.93 seconds** for the weekly command and **83.09 → 24.78 CPU-seconds** across the service. Peak anonymous memory rose from **87.77 to 153.94 MiB**. These measurements cover the combined changes below. They cannot establish how many milliseconds any one change saved.

## How payments stay consistent

[Shared decisions](../../demo/index.html#decisions) · [End-to-end flow](../../demo/index.html#process)

Try **Bill now** with Mantas in the [live demo](demo.md). His €50 cannot cover the €80 invoice. A €30 top-up posts a credit and the full €80 settlement in one transaction. The wallet ends at €0. Repeat that request with its original key to inspect the saved receipt.

| Rule shared by both engines | Why | Alternative and consequence |
|---|---|---|
| Accept positive EUR amounts as exact [integer cents](../../stacks/traditional/app/Shared/EurAmount.php). Return decimal strings. | Reject invalid precision and overflow before posting. | Floating point would require an explicit rounding policy. |
| Issue one invoice per client for all arrived, unbilled orders selected in a pass. | Locked order IDs determine both sum and membership. A retry skips already linked rows. | One invoice per order would multiply settlements and journal entries. A large client can still dominate one transaction. |
| [Settle](../../stacks/traditional/app/Billing/SettleOpenInvoices.php) in issue-time and ID order. Stop at the first shortfall. Retry on top-up. | Smaller invoices cannot jump the queue. An unaffordable invoice stays open in full. | Partial payments would require outstanding-amount tracking. Reserving funds would change manual charges. Today they can spend the available balance, or return 409 with the shortfall. |
| [Lock wallets](../../stacks/traditional/app/Shared/ClientTransaction.php) by ascending ID at READ COMMITTED. Append each change to the [journal](../../stacks/traditional/app/Wallet/WalletWriter.php). | Two charges cannot both spend the same funds. A later statement sees committed changes after a wait. | An optimistic version check would move contention to retries. One hot wallet still serializes its writers. |
| Save each keyed result, including a business decline, in that same transaction. | A lost confirmation can follow a successful commit. Retry the original client, operation, cents and key. Changing the payload returns 409. | Mandatory keys would break existing callers. Unkeyed writes need investigation before retry. Stored receipts have no expiry. |

Monday 08:00 in Europe/Vilnius is a scheduling assumption. The [five-minute check](../../stacks/traditional/routes/console.php) catches up after downtime. It scans for the latest due week, even if several weeks were missed. There is no arrival timestamp from which to reconstruct separate historical cutoffs. The [recovery guide](operations.md#how-the-weekly-run-recovers) explains partial commits, pending clients and retries.

## What TPE changes

[TPE decisions in the demo](../../demo/index.html#decisions/tpe)

### HTTP and the first payment

- **Reuse the kernel.** Traditional boots Laravel per request and can reuse a database connection. The [TPE master](../../stacks/tpe/runtime/worker.php) loads Composer and common class definitions before forking. Five API workers each boot their own kernel and open their own connection. Each handles one request at a time, clears scoped state, and discards a failed or dirty connection. This saves repeated setup but retains memory. Review new static caches and session settings for cross-request state.
- **Check readiness in every process.** An external health probe can keep hitting the same worker. Each API worker therefore runs the existing client summary once in a read-only transaction and discards the reply. No dummy payment is posted. Demo workers wait for the session to select a database. At 500 payments/s, first-second p99 was 12.36 ms for Traditional and 8.94 ms for TPE.
- **Specialize a single wallet.** The payment path uses a primary-key lock instead of building and ordering a one-element array. [Receipt lookup](../../stacks/tpe/app/Accounts/AccountWrite.php) fetches only operation, cents, status and response on the write connection. A bound insert stores the result. A worker-local cache could lose replay consistency across processes. The full checkout includes [parity tests](../../stacks/tpe/tests/Feature/PaymentReadPathTest.php) for the separate SQL paths.

### Finding eligible work and reading history

| Change from Traditional | Reason | Cost and evidence |
|---|---|---|
| Replace separate ready-order and invoice indexes with an owner-and-order index. Reserve page space with order fillfactor 47 and wallet fillfactor 48. | Index keys stay unchanged when linking an invoice. PostgreSQL can keep the updated tuple on the same heap page. | At 6M, heap-only order updates went from 0% to 100% in this fixture. Order indexes fell from 619 to 310 MiB. The orders heap grew from 732 to 744 MiB. Page density can change these ratios. |
| Record a range per wallet for each statement producing billable orders. [Stream the ranges](../../stacks/tpe/app/Billing/CandidateClients.php) in owner order, combine bounds with a window and recheck actual eligible orders in each range. | Avoid scanning a customer's entire billing history or maintaining a single contended counter. Stop after a page of 500 candidates. | Cancelled work may leave stale hints. The extra range lookup and eligibility probe make discovery more expensive than the original partial index. |
| Save one immutable sorted list of order IDs per invoice. [Detailed reads](../../stacks/tpe/app/Accounts/GetClient.php) join lists only for visible invoices. Summary reads skip them. | Traditional aggregates matching order IDs on each detailed read. TPE pays for that work once. | Extra storage and verification on writes. A 48,000-order history read fell from 4.27 to 1.26 ms in the [history fixture](benchmark.md#history-and-sparse-work). |

The invoice statement consumes only arrival ranges visible in its own snapshot. An arrival committed later keeps its hint. Rollback restores consumed hints. Authoritative amounts and eligibility always come from locked orders. External importers must never maintain these derived tables.

### Linking, validation and settlement

1. **Link the rows already locked.** [Scheduled issuance](../../stacks/tpe/app/Billing/IssueInvoice.php) uses the PostgreSQL tuple address and table identity within the same statement. It also checks the order ID, client ID, eligibility and exact row count. The client set was checked when locking, so this path drops a second array membership test. Manual runs keep the logical key and explicit owner scope. A physical address must never survive the statement.
2. **Check ownership once per group.** Traditional checks a composite foreign key on each linked order. TPE's [statement triggers](../../stacks/tpe/database/warehouse.sql) lock parents in ID order, verify every client and invoice pair, and validate totals. The immediate composite foreign key now connects each immutable line list to its invoice. Wallet entries keep their native invoice reference. At 6M the measured invoice foreign-key queries fell from 6.15 million to 300,000, including the journal checks. Their cumulative time fell from 4.99 to 0.27 s. This adds trigger logic and changes the schema for direct SQL consumers.
3. **Keep imports strict.** Scheduled updates group newly linked orders once for locks, totals and IDs. A second attachment cannot replace an existing list. General imports validate persisted lines, including a statement mixing inserts and updates. A deferred constraint requires a real linked order at commit. A billed order's old invoice ID is checked by an immediate AFTER trigger, avoiding an extra row lookup on ordinary links. When several constraints fail, error order can change.
4. **Reuse two statement handles.** [WeeklyStatements](../../stacks/tpe/app/Billing/WeeklyStatements.php) binds fresh parameters to the issuance and settlement summaries within one worker and PDO session. It drops a failed handle and rejects a replaced connection. One-shot statements remain appropriate for manual runs and payments. Reused plans can be a poor fit for unusual customer sizes.
5. **Keep credit-specific work on the credit path.** A top-up can bound how many outstanding invoices its cents could pay. Batch settlement needs the exact open count, so it avoids planning that extra limit. After inserting settlement entries, the scheduled update restricts the exact paid IDs to the already locked clients and checks the affected count. At 6M the paid-marker statement accumulated 1.82 s versus 5.67 s for Traditional.

[Startup validation](../../stacks/tpe/docker/verify-layout.php) checks the schema and rejects missing arrival coverage or mismatched lists. [Reconciliation](../../stacks/tpe/database/reconcile.sql) independently rebuilds owners, sums and ordered IDs. Use a fresh database. Keep imports separate from scheduled transactions, leave the invoice constraint deferred and use the provided reset procedures at READ COMMITTED. A partial reset or a reset under an old transaction snapshot can invalidate ownership.

## Weekly billing

Traditional processes scheduled groups serially. TPE keeps one [coordinator](../../stacks/tpe/app/Billing/WeeklyRun.php) and permits one [helper](../../stacks/tpe/app/Billing/WeeklyWorkers.php). A lane means one transaction that may run concurrently. Pages contain up to 500 candidates. Each scheduled transaction locks at most 100 wallets. Manual billing stays serial with up to 500.

| Signal before the next page | [Scheduling decision](../../stacks/tpe/app/Billing/WeeklyPace.php) |
|---|---|
| First page, pending-only retry or fewer than two groups | Stay serial. |
| No visible HTTP sessions, a lock wait, a recent slow query, a transaction at least 8 ms old, or at least three busy sessions | Return to one lane. |
| Visible sessions idle for 100 ms | Use both lanes. A full page uses six groups of 83–84. |
| Regular traffic without those pressure signals | After three calm observations, run two groups of 77 together, then 96 on the coordinator alone. Repeat once. |
| Four sessions active within 10 ms or six within 18 ms | For up to 14 observations use nine groups of 55–56 on full parallel pages. Run a pair, then a solo group, three times. A new burst renews the window. An idle observation clears it. |

The sampler counts distinct `warehouse-http` sessions in the same database. With five API workers or four demo streams, the four-session rule is the relevant burst threshold. A recent slow query lasted at least 8 ms and ended within 100 ms. These are connection observations, not requests per second. Pressure overrides the group plan. Partial pages keep their original group sizes. A sample cannot interrupt locks already held.

A fixed pool could overlap more work. Alternating paired and solo transactions limits sustained CPU demand while giving the coordinator more work in solo periods. Smaller groups release locks sooner but need more commits. The [helper](../../stacks/tpe/docker/weekly-worker.php) uses the Illuminate database manager with explicit Compose settings and its own session. File-based configuration falls back to console boot. Review application-specific providers, transaction callbacks and listeners before adopting the lightweight path.

The coordinator holds the advisory lock through the checkpoint. Before launching a helper it acquires a shared lock, then releases the exclusive lock. Helpers hold shared locks too. Other schedulers require an exclusive lock. A lost session cannot finalize the week. No two groups in a page share a wallet.

## What costs more

- **Memory and CPU peaks.** Five PHP workers, database sessions and the billing helper consume memory concurrently. At 6M, anonymous memory after billing rose from 48.51 to 95.65 MiB and the peak including kernel and cache rose from 2,891 to 3,179 MiB. Average demand rose from 1.435 to 1.556 cores and the rolling one-second peak from 1.536 to 1.619. Total CPU fell because the command ended much sooner. At 1M both CPU peaks fell, while anonymous memory remained higher.
- **Storage and discovery.** Reserved page space grows the heap. The range scan accumulated 0.291 → 0.510 s at 6M and 0.059 → 0.088 s at 1M. At 1M the nested invoice guard also rose slightly, 0.3318 → 0.3325 s. More groups mean more validation calls. That small difference may be noise.
- **Durable writes.** [Persistent PostgreSQL](../../stacks/tpe/compose.yaml) uses 96 MiB of shared buffers, 4 MiB of WAL buffers, a 3 GiB soft WAL checkpoint target, LZ4 full-page image compression and `fdatasync`. New WAL files skip zero initialization. The background writer can process 256 pages every 40 ms. Both writer and backend request writeback at 256 KiB. These choices shift work away from foreground writes but consume CPU, can require more disk headroom and depend on the filesystem. Synchronous commit, fsync and full-page writes stay on.
- **Cost per WAL write.** At 6M, WAL volume fell from 3,027 to 1,195 MiB. Combined write and sync time fell from 10.81 to 3.93 s across fewer calls. Mean cost per write increased from 0.634 to 0.642 ms. At 1M it rose from 0.606 to 0.619 ms. A write can cover multiple transactions. The experiment cannot assign this difference to one setting.

## What to verify

[Try a payment and a retry](operations.md#api-examples) · [Inspect real execution](demo.md) · [Check the ZIP or run the tests](verification.md) · [Read the measurements and limits](benchmark.md) · [Plan external integrations](integrations.md)
