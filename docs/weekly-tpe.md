# Scheduled billing under payment traffic

[Final paired results](../TheoreticalPerformanceEngine/weekly-report.html) · [Numbers per run](../TheoreticalPerformanceEngine/weekly-results.json) · [Run the demos](../README.md#live-demo) · [Deploy and roll back](resident.md)

## Why did 60 seconds become 100?

The earlier [HTTP comparison](../TheoreticalPerformanceEngine/core-report.html) measured one full command at 60.12 s with Traditional HTTP and one at 100.80 s with resident HTTP. Both used the same Artisan process for billing. The four-stream payment window actually shrank from 6.575 to 4.965 s. That comparison did not record SQL plans. It cannot establish the exact cause of the 40.68 s difference.

A repeat on the previous path took 69.68 s, with 52.46 s of SQL execution in the invoice and order-linking statement. On a growing table, a foreign-key check can keep a sequential scan chosen while invoices were nearly empty. In one instrumented experimental run it consumed 49.87 s across 6.15 million calls. Nested query durations and overlapping workers must not be added to wall time.

A smaller serial diagnostic with 5,000 wallets and 50,000 orders reproduced the issue. Both paths performed 55,000 checks. Invoice table statistics recorded 55,053 sequential scans and 137,626,710 rows read on the original path, versus one scan and zero rows read sequentially on the optimized path. The nested checks took 3,192 and 43 ms respectively. Both runs reconciled with identical financial state. The planner and automatic statistics updates can make this effect vary between runs.

## What changed

* **Link the rows already locked.** The TPE scheduled path uses the PostgreSQL tuple address and table identity within the same SQL statement that locked each order. It retains the logical order and customer checks, eligibility filter, row counts, totals, foreign keys and triggers. No tuple address is persisted. A transaction-local `enable_seqscan = off` discourages the stale scan and favors existing indexes. It expires on commit or rollback. The setting affects other queries in that billing transaction and can be worse for a different distribution.
* **Keep one scheduler.** Start serially. After the first page, split eligible pages into disjoint groups of at most 100 wallets. The coordinator can run one group alongside up to four PHP helpers with separate database sessions. It acquires a shared advisory lock before releasing its exclusive lock. Every helper verifies the coordinator and holds a share while working. Competing schedulers still require the exclusive lock. Only the coordinator writes the checkpoint after complete replies and clean worker exits. The scheduled transaction checks the original PDO handle before posting.
* **Protect interactive traffic.** In five paired trials a fixed five-lane prototype reduced median weekly time from 60.78 to 23.00 s but raised median HTTP p99 from 4.65 to 10.83 ms. The final version checks PostgreSQL activity once per eligible page. If a resident HTTP connection is busy or was active within 100 ms, that page executes serially. This does not preempt a running group. It is a scheduling hint with no hard latency bound. The resident worker supplies `PGAPPNAME=warehouse-http` unless one is already configured. Custom naming, connection proxies, roles with limited statistics visibility or disabled activity tracking can obscure this signal. For those deployments start with one lane.
* **Keep recovery explicit.** Lock ordering, oldest-first settlement within each wallet, exact cents, keyed receipts, synchronous commits and reconciliation are unchanged. Extra workers may interleave invoice IDs between customers. A missing reply, process loss or a wait over 90 seconds for a helper result can interrupt a scan. Committed groups remain committed. Inspect the error, reconcile and rerun `invoices:generate --if-due --json`. A full rescan considers currently eligible orders. A saved failed-client list retries just those IDs serially. There is no global all-week transaction or guarantee of contiguous invoice IDs.

Regular Compose keeps the original query and single lane. The resident overlay and purple demo enable `TPE_WEEKLY=1`. Set `TPE_WEEKLY_WORKERS=1` to keep indexed linking with one lane. The maximum is five including the coordinator. Set `TPE_WEEKLY=0` in the resident overlay environment to disable both changes. The manual command without `--if-due` retains its 500-wallet limit. The regular payment code, schema, persistence and validation do not change. Budget up to four additional PostgreSQL connections and PHP processes per large weekly run. Keep direct session connections for advisory locks.

## Reproduce the final series

For a machine with little CPU headroom, try one TPE billing worker. In a fresh PowerShell terminal set `$env:TPE_WEEKLY_WORKERS="1"` and run `docker compose up`. On Linux or macOS use `TPE_WEEKLY_WORKERS=1 docker compose up`. The two demo engines remain available. This controls how many scheduled groups TPE executes at once. It leaves the number of HTTP workers and the transaction size alone. For the default, stop the project and run `docker compose up` from a new terminal without this setting.

Use an idle Linux Docker host with cgroup v2, Compose, Bash, Python 3.10+ and several GiB of free disk space. Run these commands in the extracted ZIP. The lab creates a unique disposable Compose project. The scripts replace its fixtures. Do not point them at a running service or another lab.

```sh
cd TheoreticalPerformanceEngine
export TPE_HOME="$(mktemp -d)"
bash stack init
bash stack runtime
python3 -B weekly_integrity.py
python3 -B weekly_plan.py
export TRIAL=full
python3 -B -c "from metrics import envinfo; envinfo()"
python3 -Bu weekly_profile.py R:adaptive1:fast R:control1:base R:control2:base R:adaptive2:fast R:adaptive3:fast R:control3:base
python3 weekly_report.py "$TPE_HOME/results/full" "$TPE_HOME/report"
bash stack down
```

For a separate three-way check, insert `TRIAL=cost python3 -Bu weekly_profile.py R:serial:one R:standard:base R:adaptive:fast` before teardown. Inspect `recorded.json` in each subdirectory of `$TPE_HOME/results/cost`. Divide `usage.db.cpu_us` by one million for cumulative PostgreSQL CPU seconds. The `weekly` value is elapsed time. Repeat in different orders before choosing settings for a deployment.

The report command also works on an extracted evidence archive. Give it the path to `results/full` and an empty output folder. It recalculates request percentiles from monotonic timestamps and checks run metadata. In the archived exploratory series `before1…5` is the original scheduler and `new1…5` is the intermediate fixed-width prototype. The final series uses `control1…3` and `adaptive1…3`. Both sides of the final comparison used the same resident API and the same release build, changing only the scheduler flag.

Each trial uses fresh synthetic data in a persistent PostgreSQL 17 volume, 150,000 customers, 40 orders each, 5,000 charges and 5,000 top-ups with distinct keys. Four closed-loop streams open fresh TCP connections. The timer includes launching Artisan and waiting for it to exit. It excludes seeding, the separate checkpoint, verification and restart. PostgreSQL uses READ COMMITTED with fsync, full-page writes and synchronous commit on. The driver requires committed invoices and an active scheduler lock before dispatch and the lock after the last reply. It matches every successful HTTP response against a receipt, verifies totals, restarts PostgreSQL, retries the due command and two keys, then checks the books again. PostgreSQL CPU comes from the container cgroup. WAL is the difference in insertion positions, including any background activity.

The recorded host was a shared Ryzen 9 9950X Linux machine with database and service restricted to logical CPUs 0–7 and generation on 8–11. The machine also handled setup and verification work. The sample is small and sensitive to contention. The results describe this workload. They are neither a throughput ceiling nor a promise for the employer's hardware. Sustained resident activity can keep the scheduler serial.

## Exercise recovery and the demo

`weekly_integrity.py` compares debt, 50,000 lines for one wallet, overflow, busy rows, partial completion and failed commit recovery. It also faults a helper at commit while a credit and second scheduler race. The failure test checks the missing checkpoint, committed peers, rollback of the affected group, exact replay and final reconciliation. The original smoke, scale and transaction tests still run via `sh scripts/ci.sh`.

For an optional browser check, use a fresh local project, a free port 8090, Playwright for Python and its Chromium browser. The second test deliberately stops and restarts **only** the named test controllers. Close the ordinary comparison demo first.

```sh
docker compose -p wb-week-ui -f compose.dual.yaml up --build --wait
python3 TheoreticalPerformanceEngine/demo_check.py 8090 8090/tpe
python3 TheoreticalPerformanceEngine/dual_check.py wb-week-ui
docker compose -p wb-week-ui -f compose.dual.yaml up --wait
docker compose -p wb-week-ui -f compose.dual.yaml exec -T -e WEEKLY_FULL=1 tpe-demo php scripts/demo-smoke.php
docker compose -p wb-week-ui -f compose.dual.yaml down -v
```
