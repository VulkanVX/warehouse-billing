# Research log and continuation

All commands run in the TPE directory on the Linux host unless a path says otherwise. The original checkout stayed on 49e12a5. The separate research clone has no upstream. The original app containers and their volumes were outside this study.

| Milestone | What was actually exercised | Evidence |
|---|---|---|
| Baseline | Parent CI, 178 tests and 1,491 assertions. Original weekly script with fresh Compose volumes, 150,000 clients, 6 million orders, 10,000 mixed payments, verified again after restart. | ci.log, historical/ |
| Minimum slice | Compiled blocking C++, prepared function, PHP adapter, SQLite WAL, direct clients, SELECT, row write, fixed and validation HTTP. First PHP → SQL → PHP receipt matched. | main/, second/ |
| Contract | Corrected PHP escaping, route precedence, a stale PostgreSQL connection at shutdown, ephemeral port discovery, the lab fixture seed marker and the embedded first-install checkpoint. | checks/retry-check.log, checks/fresh.log, main/oracle-*.json |
| Alternatives | Added X after profiling synchronous waits. Measured wider concurrency, compilation flags, file journal, hot wallets, older history, plan choices and scheduling fairness. | variants/, compiler/, layers/, tuning/, plans/ |
| Reliability | Deferred SQL error, process death, restart, duplicate keys, 600 tied invoices, two schedulers, sanitizer build, and the 30-minute request schedule. | checks/, soak/ |
| Release comparison | Five alternating orders of all HTTP variants, wider concurrency checks, isolated late repeats, then a separate large fixture. | decision/, peak/, final/, extended/ |

## Continue

Choose a fresh short working path and export it before all commands in the same terminal.

```sh
export TPE_HOME="$(mktemp -d /tmp/tpe-study.XXXXXXXX)"
bash tpe check
bash tpe quick
bash tpe full
```

The long sequence can also be inspected by stage. Keep the same environment for the following commands. These change fixtures in this disposable lab. Use a new TRIAL for independent checks. Run sequentially.

```sh
export BUILD=Release
TRIAL=planner-repeat python3 -Bu layers.py planner
INDEX_BILL=1 SHORT_BUSY=1 YIELD_US=200 TRIAL=matched-repeat python3 -Bu study.py decisive
TRIAL=extended-repeat python3 -Bu extended.py
```

The earlier measurements were generated in stages. The first measurements predate the optional asynchronous worker, trace hooks and the final installation fixes. The later tests used the expanded source. This repository includes the reports and summaries. Follow the [lab instructions](README.md#run-and-inspect-the-measurements) to generate fresh raw observations and local logs. Keep those data separate from service databases.

## Boundaries

The report covers the measurements available on this machine. A power-cut test, production traffic distribution, a verified native implementation of every possible external import, a fully isolated IO environment and fixed identical memory limits remain open. The 30-minute soak exercises the E profile only. The other paths have separate recovery and saturation trials. The 150,000-client extension is a single full-size cross-check for C and E. Use the five matched smaller runs for dispersion. The controls do not establish a universal 1 ms service objective.
