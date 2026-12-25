# Payment latency while billing

For the regular API with **10,000 payments inside one weekly run**, see [the persistent PostgreSQL benchmark](weekly-benchmark.md). The shorter test below samples payments for the duration of a manual invoice command. It remains available for comparison with the original implementation.

Run from the repository root in a POSIX shell with Docker Compose 2.20 or later and Linux containers. The harness creates a separate project, builds the app, migrates PostgreSQL, runs five rounds and tears down its own volumes. It starts the app without the scheduler or demo. The only published port is a temporary loopback port.

```sh
sh scripts/benchmark.sh > candidate.jsonl
```

Progress and each round's summary go to stderr. Keep the JSON Lines file from a successful run. Each row includes the number of accepted payments (including warm-up), the measured count, billing duration, nearest-rank percentiles and raw samples in the form `[worker, start_ms_since_billing_began, elapsed_ms]`.

## What is timed

Each round starts with 10,000 clients, €20 each, and ten arrived €1 orders per client. Four PHP processes send real HTTP requests over loopback to the app container's existing server. Workers 0 and 2 top up one cent, workers 1 and 3 charge one cent. Each uses a distinct idempotency key per request. A fixed stride distributes traffic over the same wallets that billing is processing. Each worker waits for the response before sending again.

After each worker has completed a payment, the parent times `Artisan::call('invoices:generate', ['--json' => true])` with a monotonic clock. The timer excludes Laravel startup, fixture loading, replay and checks. Payment latency covers the HTTP call through reading the complete response, including connection setup, queuing, Laravel, lock waits and PostgreSQL. All requests **started** during the billing command count, including those finishing after it returns.

Every payment must return HTTP 200 and the right client ID. Each round requires 10,000 invoices issued and paid, €100,000 collected, 100,000 linked orders, the expected wallet sum, one receipt and payment entry per accepted request by count, zero collected on replay and a successful `billing:reconcile`. A failed request, failed check or fewer than 100 timed requests fails the run.

## Compare with the original

Use a checkout with Git history. Build two copies of the original project and overlay only the candidate app code on the second. Run in both orders on the same host to reduce order effects. Allow other tests to finish first.

```sh
set -e
original=$(mktemp -d)
candidate=$(mktemp -d)
git archive 2b7ef26 | tar -xf - -C "$original"
git archive 2b7ef26 | tar -xf - -C "$candidate"
git archive 76fdc72 app | tar -xf - -C "$candidate"
cp scripts/benchmark.sh scripts/benchmark.php "$original/scripts/"
cp scripts/benchmark.sh scripts/benchmark.php "$candidate/scripts/"
(cd "$original" && sh scripts/benchmark.sh) > orig.jsonl
(cd "$candidate" && sh scripts/benchmark.sh) > candidate.jsonl
(cd "$candidate" && sh scripts/benchmark.sh) > candidate-2.jsonl
(cd "$original" && sh scripts/benchmark.sh) > orig-2.jsonl
```

Pool individual latencies across the two runs for each version. The billing statistic is the median of ten command durations. This optional summary uses Python 3's standard library.

```sh
python3 - <<'PY'
import json, math, statistics
for version in ('orig', 'candidate'):
    rounds = []
    for suffix in ('.jsonl', '-2.jsonl'):
        with open(version + suffix) as f:
            batch = [json.loads(line) for line in f]
            assert [r['round'] for r in batch] == [1, 2, 3, 4, 5]
            rounds.extend(batch)
    ms = sorted(t for r in rounds for _, _, t in r['samples'])
    pct = [round(ms[math.ceil(p * len(ms) / 100) - 1], 2) for p in (50, 95, 99)]
    print(version, len(ms), pct, round(statistics.median(r['billing_ms'] for r in rounds)))
PY
```

## Alternating individual rounds

For a closer comparison under changing machine load, use a full Git checkout containing both revisions and run `sh scripts/benchmark.sh --compare`. This exports the original (2b7ef26) and the application changes (76fdc72), copies the same payment harness into each and starts two independent stacks. Only one runs a workload at a time. The order is original, candidate, candidate, original, repeated ten times. This keeps both databases warm between rounds. The temporary directory printed on stderr retains source exports and both output files. Remove it after saving the results.

From that directory the following command pools the measurements.

```sh
python3 - <<'PY'
import json, math, statistics
for name in ('before', 'after'):
    with open(name+'.jsonl') as f:
        runs = [json.loads(line) for line in f]
    assert [r['round'] for r in runs] == list(range(1,21))
    ts = sorted(t for r in runs for _,_,t in r['samples'])
    print(name, len(ts), [round(ts[math.ceil(q*len(ts)/100)-1], 2) for q in (50,95,99)],
          round(statistics.median(r['billing_ms'] for r in runs)))
PY
```

| Alternating series | Timed payments | p50 ms | p95 ms | p99 ms | Median billing ms |
|---|---:|---:|---:|---:|---:|
| Original | 6,898 | 18.45 | 46.96 | 93.24 | 1,918 |
| Candidate | 6,992 | 18.57 | 47.69 | 95.36 | 2,069 |

All 40 rounds reconciled. The p99 gap was smaller in this series, while median billing was 151 ms higher. Per-round p99 ranged from 42 to 150 ms across both builds. SHA-256 prefixes for the two raw files are `e71344d02383` and `20f2981d83f5`.

The same comparison was repeated end to end using the packaged `--compare` command. All 40 additional rounds reconciled. Median billing was nearly identical during this more stable interval. The raw file identifiers are `4fd9356d4a3a` and `fe41cc401c62`.

| Repeat | Timed payments | p50 ms | p95 ms | p99 ms | Median billing ms |
|---|---:|---:|---:|---:|---:|
| Original | 9,598 | 7.00 | 14.01 | 43.14 | 999 |
| Candidate | 9,552 | 7.01 | 13.97 | 42.10 | 996 |

Compare within each series. The earlier spikes were real observations, and their cause remains unresolved. The repeat did not show a consistent latency regression or speedup. Host conditions were uncontrolled, so these results do not prove equivalence.

## Five-round batch comparison

Shared Linux x86-64 host, Ryzen 9 9950X, 32 logical CPUs, 123 GiB RAM, Docker 29.1.3, Compose 2.40.3, PHP 8.4.29, Laravel 12.78 and PostgreSQL 17. Both versions used identical benchmark scripts. The only production files that differ are `WeeklyRun.php`, `BillingInvariant.php` and `ApiErrors.php`. The benchmark exercises the normal billing command and payment path. It does not enter `WeeklyRun::run()`, inject errors or measure the interactive demo.

| Version | Timed payments | p50 ms | p95 ms | p99 ms | Median billing ms | Billing range ms |
|---|---:|---:|---:|---:|---:|---:|
| Original `2b7ef26` | 4,419 | 7.62 | 18.70 | 46.75 | 1,056 | 981–1,586 |
| Candidate app `76fdc72` | 4,152 | 7.49 | 47.09 | 93.83 | 1,063 | 990–3,377 |

All 20 rounds passed the integrity checks. **The candidate had higher pooled p95 and p99.** Its first run included two slow rounds with p99 of 158 and 115 ms and billing durations of 3,377 and 2,350 ms. The second run's pooled p99 was 46 ms. All samples are included. Shared host load was uncontrolled and the cause of the elevated tail remains unresolved. Repeat on an idle, dedicated host before drawing a performance conclusion.

Closed-loop traffic slows as latency rises, so this test cannot predict overload at a fixed arrival rate. It also excludes external network delays, TLS, concentrated traffic on a single wallet and production web-server behavior.

### Run identifiers

Each row identifies one five-round JSON Lines file by its SHA-256 prefix. The final comparison above uses only the final series. The earlier series tested an intermediate `WeeklyRun.php` (SHA-256 prefix `424d8f2c9fb9`) before the final unlock and error-handling changes. Both series used the same original revision and harness.

| Series | File in execution order | SHA-256 prefix | Timed payments | p50 ms | p95 ms | p99 ms |
|---|---|---|---:|---:|---:|---:|
| Earlier | `orig.jsonl` | `f4bb592aa8ae` | 1,967 | 10.20 | 21.45 | 50.44 |
| Earlier | `candidate.jsonl` | `754e799271d2` | 2,264 | 7.55 | 15.08 | 51.62 |
| Earlier | `candidate-2.jsonl` | `5f5121092c94` | 1,902 | 15.39 | 30.20 | 75.32 |
| Earlier | `orig-2.jsonl` | `5192b9e0b629` | 2,152 | 7.98 | 20.89 | 64.20 |
| Final | `orig.jsonl` | `9159260396e5` | 2,030 | 9.80 | 21.34 | 55.70 |
| Final | `candidate.jsonl` | `71eae8a9ceca` | 1,831 | 8.88 | 69.25 | 112.08 |
| Final | `candidate-2.jsonl` | `7feba88ba2ac` | 2,321 | 7.07 | 15.27 | 46.23 |
| Final | `orig-2.jsonl` | `5afa60925508` | 2,389 | 6.91 | 14.35 | 42.63 |
