# Does the idle TPE demo slow Traditional?

The first three measurements gave 25.40 seconds for 10,000 mixed payments with TPE stopped and 28.12 seconds with TPE idle. The difference between those medians is 10.7%. The observations span a busy period on a shared machine and the second run of every pair took longer, including one where TPE was stopped. Another Docker build also started during that series. The old samples lack the per-run resource counters needed to assign the difference to a single cause.

## Repeat the original workload

I tested the published v1.6.1 code on the same Linux machine in a disposable Compose project. The Traditional controller, its two databases and the gateway stayed running. I stopped or started the TPE controller and its two databases. The first condition in each pair alternated in a balanced four-pair pattern. Each measurement followed five seconds of settling and 1,000 verified warm-up payments in a separate warehouse.

| Median across eight trials per condition | TPE stopped | TPE idle |
|---|---:|---:|
| Server loop for 10,000 payments | 23.99 s | 22.51 s |
| Private HTTP p50 | 7.99 ms | 7.42 ms |
| Private HTTP p95 | 11.95 ms | 11.29 ms |
| Private HTTP p99 | 13.19 ms | 12.27 ms |
| Traditional controller and workers, CPU time | 61.31 s | 58.47 s |
| Traditional playground PostgreSQL, CPU time | 31.32 s | 31.29 s |

Traditional was slower with TPE idle in two of eight pairs. One exceeded 10%. Paired changes ranged from −28.3% to +24.1%, with a median of −3.2%. The three idle TPE containers together consumed a median 0.088 CPU-seconds per 10,000-payment run. In one pair, host CPU utilization was 42.7% during the stopped run and 16.9% during the idle run. The retest does not show a repeatable 10% penalty or establish a speed benefit from keeping TPE up.

## Remove repeated work

The four HTTP workers handle 2,500 groups of four requests. Each group waits for its last reply. Most time was spent in these groups. The database and PHP workers account for much more CPU time than the idle peer. A fresh Laravel request can still reuse the parsed configuration.

The Traditional demo now builds one private configuration file at startup after generating the container key. Only the two standing and two temporary playground listeners use it. Every request boots Laravel, selects the session database before querying, and opens an independent PostgreSQL connection. The file contains local settings and credentials, so it is owner-only and rebuilt at startup. No balances, payment responses or customer data are cached. Recreate the demo after changing its environment. TPE, the regular API, the weekly job and payment transaction code are unchanged.

The smoke test switches between two session databases with the same client ID, key and charge. Each session must return its own recorded outcome on retry. It also checks the four-way distribution, lost confirmation, rollback, lock contention and rejection of incorrect ledger totals.

## Check the change separately

In a second experiment I compared three conditions in four blocks, rotating their order. A ran the original code with both demos up, B ran the update with both up, and C ran the update with its TPE demo stopped. The original project stayed available throughout. The two conditions used for the before/after comparison had the same background containers. These results belong to a different test window from the eight-pair retest.

| Median of four runs | A · Before | B · After | C · After, TPE stopped |
|---|---:|---:|---:|
| Server loop per 10,000 payments | 18.94 s | 17.84 s | 20.79 s |
| Private HTTP p50 | 6.75 ms | 6.27 ms | 7.57 ms |
| Private HTTP p95 | 7.89 ms | 7.53 ms | 10.37 ms |
| Private HTTP p99 | 8.53 ms | 8.82 ms | 11.31 ms |
| Traditional controller and workers, CPU time | 45.62 s | 41.27 s | 52.53 s |
| Traditional playground PostgreSQL, CPU time | 30.50 s | 30.25 s | 31.07 s |

With both demos available, the change reduced median duration by 5.8% and Traditional container CPU time by 9.5%. Three of four blocks finished faster. One took 14.2% longer. The median of run-level p99 values rose by 0.29 ms even though three individual p99 comparisons improved. The small sample and variable host make precise tail claims unwarranted.

The updated build was slower with TPE up in one of four comparisons against C. The direction varied. Neither study establishes that an idle TPE instance makes Traditional faster. These measurements cover an idle peer, not two simultaneous stress tests.

## Reproduce on Linux

Use local Docker with cgroup v2, Compose and Python 3.10 or later. Run in an idle environment with no competing load tests. Use only a trusted checkout. Both commands create fresh projects with random loopback ports and remove their own test containers and volumes afterwards.

```sh
# From the current repository root
git worktree add --detach ../warehouse-v161 v1.6.1
cp TheoreticalPerformanceEngine/traditional_impact.py ../warehouse-v161/TheoreticalPerformanceEngine/
cp TheoreticalPerformanceEngine/demo_pair.py ../warehouse-v161/TheoreticalPerformanceEngine/
python3 ../warehouse-v161/TheoreticalPerformanceEngine/traditional_impact.py > baseline.jsonl
python3 TheoreticalPerformanceEngine/traditional_impact.py --pairs 4 --reference ../warehouse-v161 > comparison.jsonl
```

With a ZIP, extract a second copy from the [v1.6.1 tag](https://github.com/VulkanVX/warehouse-billing/archive/refs/tags/v1.6.1.zip) and use its folder in place of `../warehouse-v161`. For a quick functional check use `--pairs 2 --requests 100`. The no-reference command on the current checkout measures just the updated build.

Each run requires 10,000 successful request timings, 2,500 responses per worker, 10,000 distinct receipts, 10,000 non-opening ledger entries, €10,000 across all 100 wallets and a clean reconciliation. The harness checks progress roughly every 350 ms. It does not open a browser tab or run the UI readiness timer. A separate browser check covers that flow. Server-loop time includes the batch checks, progress publication and reconciliation. The cgroup window includes session setup, polling and closure as well. CPU seconds across processes can exceed wall time. Percentiles use nearest rank within a run. Medians use whole trials. Ratios of medians and medians of paired changes can differ.

See the [trial records](../TheoreticalPerformanceEngine/traditional-impact.json) and the [original measurements](../TheoreticalPerformanceEngine/demo-comparison.json). Measured results depend on CPU scheduling, disk activity, Docker and the workload. Running two active load tests concurrently is a different experiment. For a lower memory footprint, start only one of the [standalone demos](demo.md#startup-options).
