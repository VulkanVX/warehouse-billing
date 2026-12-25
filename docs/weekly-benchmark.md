# 10,000 payments during weekly billing

This test drives the normal Laravel API through its published loopback port and runs the same `invoices:generate --if-due --json` command as the scheduler. It uses a persistent PostgreSQL 17 volume, independent of the HTML demo and its sandbox.

To see this workload in a browser, start the [live weekly demonstration](demo.md#weekly-billing-with-10000-payments). It adds traces, uses private HTTP workers and runs in an isolated demo stack. Use the independent procedure below for comparable latency measurements and the database restart test.

## Run locally

Use Python 3.9+ with Docker Compose 2.20 or later and Linux containers. No Python packages are needed. From the extracted source directory, run the following command with a **new output directory** outside the build context.

```sh
python3 scripts/weekly-benchmark.py ../weekly-results
```

Allow several minutes and free disk space for six million orders, indexes and PostgreSQL write-ahead logs. The script starts a randomly named project with a temporary loopback port. It omits the scheduler so that exactly one command owns the week, verifies the project volume before loading synthetic data and removes its own stack and volumes on exit. Keep the two result files.

- `summary.json` contains timings, PostgreSQL version, initial host load where available, billing totals and restart verification.
- `payments.jsonl` contains one row per response. `start` and `end` are monotonic nanoseconds relative to launching the billing command. Subtract and divide by one million for milliseconds. `body` holds the original synthetic response.

For the weekly transaction comparison, use a Git checkout with both revisions. Use a fresh directory for each round. Keep the machine idle and avoid other tests during measurements. This POSIX example runs the two versions in both orders.

```sh
set -eu
out=$(mktemp -d)
echo "$out"
mkdir "$out/before" "$out/after"
git archive c9ae1e7 | tar -x -C "$out/before"
git archive 8e15662 | tar -x -C "$out/after"
unset BILLING_REUSE_DB
python3 scripts/weekly-benchmark.py "$out/before1" --source "$out/before"
python3 scripts/weekly-benchmark.py "$out/after1"  --source "$out/after"
python3 scripts/weekly-benchmark.py "$out/after2"  --source "$out/after"
python3 scripts/weekly-benchmark.py "$out/before2" --source "$out/before"
```

## What is measured

Each of 150,000 clients begins with a €20.00 opening entry and 40 arrived orders at €0.10. Removing the seed checkpoint makes the latest Monday due. Four closed-loop HTTP streams send 2,500 requests each with a fresh connection per request and no retries or delays. A permutation visits every fifteenth wallet once, including clients near both ends of the billing scan. Half receive a one-cent credit and half a one-cent debit. Each uses a distinct key, `weekly-<client id>`.

The first request starts after the command has both acquired the weekly advisory lock and committed invoices. The last response must arrive while that lock is still held. A short run fails instead of counting traffic outside billing. If necessary increase `--clients` in multiples of 10,000 or increase `--orders` up to 199, using identical sizes on both sides. No artificial lock or sleep prolongs billing.

Payment wall time spans the first request through the final response. Each sample includes connection setup, Docker port forwarding, server queuing, Laravel startup, database work, commit and reading the complete response. Weekly time spans launching Compose exec through command exit. The two intervals overlap. Seeding, verification and restart are outside both. Nearest-rank percentiles use the sorted sample at one-based position `ceil(p × count / 100)`.

## Weekly transaction size

The scheduler and live weekly demo now use the same `WeeklyRun` code path. It still finds up to 500 candidates per scan. After filtering out those that only need their outstanding invoices counted, it commits at most 100 wallets together. This limit also applies to the retry list and the second pass over busy wallets. The manual command without `--if-due` retains its existing 500-wallet limit.

A payment arriving after billing locks a wallet must wait for that transaction to finish. In this fixture, a full weekly transaction now processes 4,000 orders instead of 20,000. Reducing the group size shortens the work done while other clients in the group are locked. The target is fewer long waits, even when the median changes little. A wallet with a large backlog can still take longer.

This increases the planned number of commits from 300 to 1,500 on the 150,000-client fixture, excluding retries and the final checkpoint. Every wallet retains its own full set of orders and oldest-first settlement. The weekly advisory lock still spans the run. A crash can now leave part of a scan page committed. The existing order links, payment records and weekly retry logic make the remaining work recoverable. [Recovery and interruption tests](verification.md)

### Regular API rerun on persistent PostgreSQL

The test used the regular service at `c9ae1e7` and `8e15662`. Each run sent all 10,000 payments during one weekly command. Both sides passed the full checks below, including receipt replay after PostgreSQL restarted.

| Run | Wallet limit | Initial load | Payments s | p50 ms | p95 ms | p99 ms | p99.9 ms | Over 100 ms | Weekly s |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| Before 1 | 500 | 6.6 | 12.662 | 2.969 | 9.541 | 15.149 | 142.627 | 23 | 60.930 |
| After 1 | 100 | 14.5 | 8.310 | 3.086 | 4.389 | 6.271 | 24.399 | 0 | 64.033 |
| After 2 | 100 | 8.4 | 6.604 | 2.530 | 2.993 | 3.724 | 7.594 | 0 | 53.225 |
| Before 2 | 500 | 3.9 | 7.304 | 2.503 | 2.930 | 3.658 | 97.878 | 9 | 43.055 |

Pooling 20,000 HTTP responses per version, p99.9 went from **128.377 to 9.874 ms**. Requests over 100 ms went from **32 to 0**. Median HTTP latency rose slightly from 2.663 to 2.754 ms. Mean payment windows were 9.98 and 7.46 seconds. Weekly commands averaged 51.99 and 58.63 seconds, about 13% longer with the smaller groups. Initial load is the one-minute host load average. Two runs per version on a shared host cannot establish a latency bound.

### Live HTML rerun

In a separate Chrome run per build, all 10,000 payments finished while the weekly advisory lock was held. Requests over 100 ms fell from 25 to 4, and p99.9 fell from 129.276 to 10.729 ms. The earlier slowest HTTP request took 170.967 ms, including 166.90 ms on the wallet query. Only the new demo tracks the maximum wallet query across the full run. Its maximum was 44.74 ms. Its slowest HTTP request took 106.546 ms with only 0.55 ms spent on that query.

The smaller groups reduced the longest observed stalls, while the browser run also had a higher p50 (3.472 to 4.603 ms), higher p99 (6.653 to 7.881 ms) and longer payment window (10.464 to 12.325 s). The weekly command took 48.019 and 92.366 seconds respectively. Host load, timing and tracing vary. The browser comparison uses the [weekly scenario](demo.md#weekly-billing-with-10000-payments) and its private HTTP workers. It is separate from the published API measurements.

## Earlier HTTP optimization at 500 wallets

The following measurements compare `3e7c0c0` with `a74be61`. To reproduce them, use those two revisions in the exports above and run three pairs. Both revisions use the old weekly transaction size.

On this shared Linux host the median time for the 10,000 payments fell from **37.237 s to 9.684 s** (74.0% lower). Median throughput rose from **269 to 1,033 requests/s**. Each run below used independent persistent volumes, the same service worker setting and the same four load streams.

| Service | One-minute load at start | Payment wall s | Requests/s | p50 ms | p95 ms | p99 ms | Weekly s |
|---|---:|---:|---:|---:|---:|---:|---:|
| Before 1 | 22.7 | 37.237 | 268.55 | 13.567 | 18.674 | 31.512 | 57.188 |
| After 1 | 8.5 | 9.684 | 1,032.58 | 3.132 | 5.124 | 8.159 | 48.601 |
| Before 2 | 6.9 | 22.461 | 445.22 | 7.943 | 10.862 | 14.920 | 56.493 |
| After 2 | 14.5 | 8.147 | 1,227.45 | 2.692 | 3.761 | 5.609 | 50.092 |
| Before 3 | 27.1 | 47.093 | 212.35 | 17.194 | 33.432 | 43.918 | 68.237 |
| After 3 | 19.6 | 9.961 | 1,003.92 | 3.349 | 4.456 | 6.588 | 67.761 |

Pooling all 30,000 observations per version, p50 / p95 / p99 moved from **12.858 / 22.649 / 38.713 ms** to **3.115 / 4.634 / 6.887 ms**. The slowest requests took 311.374 and 164.821 ms respectively. All six runs passed, including the second round of checks after restarting PostgreSQL.

The test machine was a shared Ryzen 9 9950X with 32 logical CPUs, 123 GiB RAM and NVMe storage, Docker 29.1.3, Compose 2.40.3, PHP 8.4.29, Laravel 12.78 and PostgreSQL 17.12. Background load changed substantially, especially in the first and third comparisons. The full command includes a variable period after the last payment. The results describe these runs only. They do not establish a production capacity limit or an independent improvement in the weekly algorithm.

Two exploratory runs help explain the comparison. Configuration caching and the empty-invoice check alone took 21.334 s for payments. Connection reuse alone took 30.852 s during a slower 78.659 s weekly run. The order was before 1, caching plus invoice check, after 1, before 2, after 2, reuse alone, before 3, after 3. Host load varied too much to attribute a precise fraction of the gain to each change. To repeat the first control use `BILLING_REUSE_DB=0` with the new service. For the second, copy only `app/Http/HttpPostgresConnector.php`, `public/index.php` and `compose.yaml` from the new export into a separate copy of the old one.

### What changed in that earlier comparison

- **PostgreSQL connection reuse.** The server avoids establishing and authenticating a new connection per HTTP request. Each sequential worker keeps its own session. On checkout any unfinished transaction is rolled back, then `DISCARD ALL` clears state before Laravel reapplies its settings. This costs a round trip and retains idle connections. Scheduled commands keep independent sessions and their original advisory-lock lifetime. [Operating limits and opt-out](operations.md#http-workers-and-postgresql)
- **HTTP configuration.** Laravel builds a private configuration cache at server startup. This removes repeated configuration loading while keeping the test database and CLI environment separate. Changes to credentials require worker replacement.
- **Credits with no open invoice.** After posting a credit under the wallet lock, an indexed existence check can skip planning a multi-step settlement query. If the wallet owes money there is one extra query and the existing oldest-first algorithm runs unchanged. This workload is favorable to the shortcut because all invoices are affordable. It does not measure a backlog of unpaid invoices.

Between `3e7c0c0` and `a74be61`, worker settings, billing page size, order selection, accounting rules, transaction boundaries, receipt persistence and retry logic stayed fixed. No HTTP payments are batched. The benchmark checks `fsync`, `synchronous_commit` and `full_page_writes` are on and isolation is `read committed`.

## Correctness criteria

The run must collect €600,000.00 from exactly 150,000 paid invoices, link all six million orders, and leave €2,400,000.00 across wallets. [The database checks](../scripts/weekly-verify.sql) inspect every wallet and ledger prefix, every order link, each invoice and settlement debit, each receipt at its posting balance and the completed Monday checkpoint. The harness also compares all 10,000 HTTP bodies byte for byte with stored receipts and runs `billing:reconcile`.

It then restarts only PostgreSQL, requires the weekly command to do no work, replays a credit and a debit, and repeats all checks. A clean restart verifies persistence and reconnection. It does not simulate power loss. [Other tests](verification.md) exercise interrupted billing, duplicate keys, insufficient funds, competing writers and lost commit acknowledgement.
