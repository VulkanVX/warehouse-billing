# Traditional and TPE on the same 10,000 payments

TPE finished sooner in all eight pairs. Traditional took **7.30× as long** using the ratio of the two median server-loop times. That is **86.3% less time** for TPE. The ratio varied from 6.13× to 8.28× across pairs on a shared host.

## Results

| Measure | Traditional | TPE |
| --- | ---: | ---: |
| Server loop | 21.053 s | 2.884 s |
| Payments per second | 479 | 3,468 |
| HTTP p50 | 7.926 ms | 0.838 ms |
| HTTP p95 | 11.080 ms | 1.015 ms |
| HTTP p99 | 11.788 ms | 1.083 ms |
| Active dispatch | 20.932 s | 2.782 s |
| Runner elapsed | 21.365 s | 3.219 s |
| App and database CPU | 82.78 CPU s | 9.22 CPU s |

Each cell is the median of eight run-level values. For each run, divide 10,000 by its server-loop seconds for the rate and use nearest rank on its 10,000 private HTTP timings for percentiles. Medians use the middle two observations before rounding. The ratio of median rates can differ slightly from the ratio of median times.

**Spikes still happen.** The single slowest request across 80,000 samples per engine took 102.997 ms on Traditional and 95.527 ms on TPE. In every run the maximum occurred on request 3 or 4, the first payment to one of the two temporary workers. All samples count.

| Pair | First | Traditional (s) | TPE (s) | Time ratio |
| ---: | --- | ---: | ---: | ---: |
| 1 | Traditional | 18.612 | 3.038 | 6.13× |
| 2 | TPE | 24.783 | 3.060 | 8.10× |
| 3 | TPE | 17.402 | 2.723 | 6.39× |
| 4 | Traditional | 25.307 | 3.110 | 8.14× |
| 5 | Traditional | 18.719 | 2.679 | 6.99× |
| 6 | TPE | 23.027 | 2.782 | 8.28× |
| 7 | TPE | 19.220 | 2.869 | 6.70× |
| 8 | Traditional | 22.886 | 2.898 | 7.90× |

## What stayed the same

- One Linux Docker deployment, AMD Ryzen 9 9950X, all seven containers restricted to logical CPUs 0–7. Both demos stayed online, one under load at a time. Each went first four times. Background activity on the host could vary.
- PostgreSQL 17.12, 32 MB shared buffers, Read Committed isolation, synchronous commit, fsync and full-page writes enabled. The playgrounds use separate memory-backed data directories. These runs measure the live demo with weekly billing off. See the [disk-backed weekly study](weekly-tpe.md) for a different workload.
- After a two-second pause, each trial ran a separate 1,000-payment warm-up. The timed run used a fresh warehouse of 100 wallets holding €100 each. The same 5,000 one-cent charges and 5,000 one-cent top-ups used the same keys and wallet assignments. Four workers each handled 2,500 requests in groups of four, with progress every 100 payments. Two temporary workers started afresh for every run.
- Each run produced 10,000 successful receipts and 10,000 payment entries. All 100 wallets ended at €100. After built-in reconciliation, the runner independently checked each saved payment response against its expected balance and compared a digest of the keyed replies and per-wallet ledger histories across all 16 runs. Timestamps and insertion order across unrelated wallets are excluded.

The [server loop](../demo/LoadTest.php) includes dispatch, intermediate progress updates and reconciliation. Active dispatch sums the time spent sending and processing the groups. Runner elapsed includes warehouse setup and polling every 350 ms through the completed result. CPU sums the active demo container and its playground database over that window across all cores. The independent database checks and cleanup happen afterwards. HTTP time is measured inside the demo, excluding the browser.

Traditional boots Laravel with prepared configuration and connects to the database per request. TPE uses resident workers and can reuse a connection within the warehouse. This compares the complete demo paths, including their HTTP servers and caching. It cannot isolate the effect of one change or predict sustained production capacity.

## Reproduce

For a quick trial, run `docker compose up` and choose **High load → 10,000 → Mixed payments** in each live demo in turn. Open [What is TPE? → Load tests](http://127.0.0.1:8090/#mixed) for the recorded comparison.

For the full protocol, use the repository root on Linux with Python 3, local Docker Compose, cgroup v2 and readable pressure counters. Adjust the CPU set to your host. The [runner](../TheoreticalPerformanceEngine/matched_mixed.py) builds a separate temporary project on a free loopback port and removes it afterwards.

```sh
study=$(mktemp -d)
python3 -Bu TheoreticalPerformanceEngine/matched_mixed.py --cpus 0-7 --pairs 8 \
  --raw "$study/raw" > "$study/paired.jsonl"
cat "$study/paired.jsonl"
```

The [recorded run summaries](../TheoreticalPerformanceEngine/matched-mixed.jsonl) include environment settings, unrounded times, percentiles, peak request positions, worker counts, totals and the comparison digest. Run `python3 scripts/demo-metrics.py` to check the embedded charts against the stored measurements.
