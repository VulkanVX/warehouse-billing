# Traditional vs TPE measurements

[Compare all 49 metrics](../../demo/index.html#comparison) · [Engineering decisions](decisions.md) · [Run the live workload](demo.md#try-concurrent-work)

In [demo/index.html](../../demo/index.html#tpe), choose **What is TPE? → Compare all 49 metrics**. The [live gateway](http://127.0.0.1:8090/comparison) shows the same recorded results. Both builds ran on one Linux machine. **Traditional** runs Laravel per HTTP request and bills serially. **TPE** reuses Laravel workers and can overlap two billing transactions. Green means a better result for TPE, red means a worse result and gray means a tie at the displayed precision. Many rows describe the same underlying work. Counting green rows cannot tell you whether the system fits your hardware.

## What was measured

Both main cases ran four times per engine on the same host, rotating execution order. Each customer had 40 arrived orders at €0.10. A separate driver scheduled alternating one-cent charges and top-ups over HTTP before, during and after billing. These are internal wallet operations. Bank and provider latency are outside the measurement.

| Mean per run | 6M Traditional | 6M TPE | 1M Traditional | 1M TPE |
|---|---:|---:|---:|---:|
| Customers | 150,000 | 150,000 | 25,000 | 25,000 |
| Payments per second offered | 250 | 250 | 500 | 500 |
| Weekly command, s | 57.903 | **15.926** | 26.027 | **2.815** |
| Through forced database checkpoint, s | 58.322 | 16.293 | 26.387 | 3.084 |
| Total CPU, CPU-s | 83.09 | 24.78 | 48.11 | 4.66 |
| Rolling one-second CPU peak, cores | 1.536 | **1.619** | 2.031 | 1.745 |
| Peak anonymous memory, MiB | 87.77 | **153.94** | 87.33 | **142.31** |
| Peak including kernel and cache, MiB | 2,891 | 3,179 | 1,087 | 831 |
| Payment p99 during billing, ms | 3.25 | 2.27 | 6.54 | 2.10 |
| Payment p99.9 during billing, ms | 13.98 | 5.37 | 276.55 | 6.41 |
| Payment p99.9 across full stream, ms | 14.44 | 6.82 | 230.52 | 9.51 |
| Worst single payment across all four runs, ms | 47.24 | 11.32 | 516.93 | 12.15 |

The six-million-order job issued and paid 150,000 invoices of €4, collecting €600,000. The command timer includes the application's weekly completion record. Order generation, a later forced PostgreSQL checkpoint, cooldown and verification are separate. Payment timing starts at the scheduled arrival and ends when the full response arrives. A slow request can include time waiting for a free driver thread.

**Read the tails with care.** At the same offered rate, shorter commands overlap fewer payments. In the 1M case about 1,407 payments overlapped TPE billing per run, so the second-slowest payment determined p99.9. The 516.93 ms Traditional response remains in the results. PostgreSQL recorded 18.65 s of cumulative invoice foreign-key queries on Traditional versus 0.042 s on TPE in this workload. Those counters describe the whole command and cannot identify the cause of one slow payment.

**Same payment IDs.** A second calculation kept only requests scheduled while both commands were running, matching the operation, wallet and key. Across four rounds, 15,918 IDs overlapped at 250/s and 5,614 at 500/s. Mean billing p99.9 on these common IDs was 7.34 → 5.37 ms and 97.35 → 6.41 ms respectively. The two commands can still be working on different wallets at that instant. The table above includes all scheduled requests in each window.

**Resource accounting.** CPU-seconds sum service work. The rolling peak measures the most work in any one-second interval. A shorter job can require more simultaneous CPU. Anonymous memory excludes file cache and shared buffers. The broader measurement includes kernel and cache usage. The 6M run used less total CPU but more memory and a higher rolling peak. At 1M, both CPU peaks were lower, but anonymous memory stayed higher. [Decision notes](decisions.md#what-costs-more) explain the trade-offs.

## Same orders, different business workload

Two exploratory cases each ran **once per engine** at 250 additional payments/s. The many-customer case used an 8 GiB database container ceiling. The main and older-bill cases used 4 GiB.

| Six million new arrivals | Settlements | Traditional | TPE |
|---|---:|---:|---:|
| 2.4 million customers with two or three orders each | 2.4 million | 474.07 s | 170.46 s |
| 150,000 customers plus 225,000 older unpaid invoices | 375,000 | 52.58 s | 19.27 s |

With many small accounts, TPE's payment p99 rose from 5.33 to 8.33 ms and cache-inclusive peak memory rose from 4,459 to 7,233 MiB. The same number of orders required 16 times as many new invoices and wallet settlements. In the older-bill run, top-ups also settled invoices. Adding those payments to each command's collections reconciled to €825,000 on each engine. Customer count and existing debt matter when sizing a deployment.

## History and sparse work

A separate PostgreSQL fixture held 12 weeks of settled invoices for 8,001 customers. Warm results are medians of six queries in one fixed-order setup, excluding HTTP and commit. The original indexes and TPE returned equivalent records. The additional lists and arrival ranges occupied 14.69 MiB in that fixture.

| Query | Traditional layout | TPE layout |
|---|---:|---:|
| Ordinary 12-invoice history | 0.0685 ms | 0.0545 ms |
| Large customer with 48,000 prior orders | 4.27 ms | 1.26 ms |
| Two pages of sparse work, 616 customers | 8.99 ms | 9.34 ms |

## Run a local check

Use **High load → Weekly billing** in either [live controller](demo.md). The demo sends a fixed 10,000 payments over four streams and checks that all of them overlap the job. The comparison above used continuous scheduled arrivals. Those two procedures answer different questions.

**Full checkout only.** To exercise the API independently of the demo, open a terminal in either [stacks/traditional](../../stacks/traditional/) or [stacks/tpe](../../stacks/tpe/). Use Python 3.10+ and Docker Compose. Choose a new output directory.

```sh
python3 scripts/weekly-benchmark.py results-01
```

The [Traditional script](../../stacks/traditional/scripts/weekly-benchmark.py) and [TPE script](../../stacks/tpe/scripts/weekly-benchmark.py) each build a separate project, check persistent storage and durability settings, verify receipts and ledger totals, restart PostgreSQL and check replay. Each writes `payments.jsonl` and `summary.json` and removes its temporary project. An early finish that prevents full overlap fails verification.

## Limits of the comparison

The service could use eight physical cores. The driver ran on separate logical CPUs. The host remained shared. An independent pilot took 22.89 s while storage pressure and serial fallback were elevated. Five main timed attempts stopped without a completed summary. Eleven supplemental attempts were interrupted, including two completed commands whose verification stopped. Those unverified timings are excluded. All completed comparisons retained every scheduled payment.

The local fixed-count script does not reproduce the continuous-rate driver, CPU placement or host sampling. Four runs on one host and single exploratory runs cannot establish a capacity guarantee. Measure your own storage, order distribution, concurrency and debt profile before sizing a deployment.
