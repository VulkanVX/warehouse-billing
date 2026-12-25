# Theoretical Performance Engine (TPE)

For a quick comparison, run `docker compose up` from the project root and open [Traditional](http://127.0.0.1:8090/) or [TPE](http://127.0.0.1:8090/tpe/). **What is TPE?** in the header explains the measurements and decisions. The C++ and SQLite experiments below run separately.

Start with the [weekly results](weekly-report.html), [reproduction guide](../docs/weekly-tpe.md) and [deployment guide](../docs/resident.md). The [earlier HTTP study](core-report.html) used the original v1.5 scheduler. The current **R** deployment keeps the payment actions, schema and contract and optionally accelerates due weekly runs. The purple Docker demo uses the same worker with isolated data and tracing. **S** is a separate research control that runs the B SQL function in that worker.

The commands below are a disposable lab, with unauthenticated loopback ports and synthetic records. The protected deployment uses a separate Compose overlay. Never provide company credentials or a real data directory to a lab command.

[Measurement report](report.html) · [Decisions and measurements](DECISIONS.md) · [Contract map](CONTRACT.md) · [Machine-readable results](summary.json) · [Research log](PROGRESS.md)

## Start here

Use native Ubuntu 24.04 x86-64, Docker Engine with Linux containers and Compose 2.20+, Python 3.12, GCC 13, CMake, Make, libcurl, libpq, OpenSSL and zlib development files. The [build manifest](dependencies.md) records the exact packages tested. The first build needs internet access. Extract the entire project. From the project root run `cd TheoreticalPerformanceEngine`.

| Task | One command |
|---|---|
| Verify the original situations, SQL parity and API cutover | `bash tpe core-check` |
| Repeat the original-core measurement series | `bash tpe core-compare` |
| Start C++ with PostgreSQL | `bash tpe run C` |
| Start the SQLite alternative without Docker | `bash tpe run E` |
| Check contracts, interleavings, recovery and replay | `bash tpe check` |
| Quick comparison | `bash tpe quick` |
| Full study including the historical fixture, overload and a 30-minute soak | `bash tpe full` |

Open the printed URL. The port is chosen locally. For example, replace PORT in the following command and run it twice.

```sh
curl -i http://127.0.0.1:PORT/clients/1/charge \
  -H 'Content-Type: application/json' -H 'Idempotency-Key: first-demo' \
  --data '{"amount":"1.00"}'
```

With a fresh fixture both responses show €99.00. Only one debit posts. Run `bash tpe bill C manual` in another terminal. GET now shows €64.00 and invoice INV-1. Retrying the first key still returns the original €99.00 receipt. Replace C with E for the embedded version.

Use `bash tpe bill C due` for the latest Monday at 08:00 Europe/Vilnius. Fresh installations skip the Monday before installation. `bash tpe schedule C` checks every five minutes and reconciles at 03:00 local time. `bash tpe reconcile C` checks immediately. Stop foreground processes with Ctrl+C. `bash tpe stop` stops the lab service containers and keeps their volumes. The embedded file persists independently.

## Choose a profile

| Mode | HTTP path | Storage |
|---|---|---|
| A | Original Laravel controller and transactions | Isolated PostgreSQL |
| R | Resident Laravel kernel, unchanged v1.5 actions | Same transaction classes, schema and receipts |
| S | Resident kernel plus B adapter | Same PostgreSQL function as B |
| B | Same controller with one prepared function call per warm write | Same PostgreSQL tables and receipts |
| C | C++20 with a bounded queue and dedicated blocking connections | Same function |
| X | C++20 with epoll and asynchronous libpq | Same function |
| D | Direct prepared call from the native probe, no HTTP | Same function |
| E | C++20, one SQLite owner per API process and bounded commit groups | Separate database in WAL FULL mode |

Start one service profile at a time. A and B run inside the project alongside C or X. E never posts to PostgreSQL. The E scheduler uses a second SQLite connection and the same database writer lock. No public import endpoint exists. Do not copy real data into this lab.

The repository includes recorded reports and summary data. To generate raw observations, use a fresh `TPE_HOME` and run `bash tpe core-compare`. Run `python3 core_report.py PATH/results PATH/rebuilt` with `PATH` set to that working directory to validate the 86 measured points and rebuild the reports.

## Run and inspect the measurements

The default working data directory is `.tpe-local` beside the repository. Set `TPE_HOME` to an **empty local directory dedicated to this study** to choose another location. Use a short path for Unix sockets. Service data lives under `service/`. Research uses a distinct Compose project, disposable volumes, generated ports and standalone embedded files. Research commands repeatedly clear only the selected lab fixtures. Never point them at a shared deployment. Run one research command at a time. The full study needs tens of GB free, Linux cgroup v2, apt access for build dependencies and permission to use Docker. It takes well over 30 minutes. Use a new directory for an independent run. Files with completed point summaries are reused on resume.

```sh
bash tpe quick
# With the default data location, inspect ../.. from this directory.
ls ../../.tpe-local/results/quick
```

The full run writes `results/` and `report/`. Raw TSV timestamps are monotonic nanoseconds. Negative indices identify initialization and warm-up. The first line is a header. A skipped send has error −1. Curl error 28 is a timeout. The trace fields are handler entry, queue insertion, worker start, committed result available and reply queue exit. In B and A the separate profiling router records entry, autoload end, app creation and header callback twice. PHP CPU time includes the driver. HTTP connection creation is counted separately.

After `bash tpe full`, run these commands from this folder to audit the observations and rebuild the A–E comparison. Replace `PATH` with the working directory for that study.

```sh
python3 audit.py PATH/results
python3 report.py PATH/results PATH/rebuilt
```

The original 178-test suite targets the Laravel implementation. The TPE compatibility suite exercises the HTTP and business contract independently. The stored report covers stage-by-stage runs. The long wrapper groups the same commands for a repeat and was not timed as a single invocation. The original measurements include overlapping exploration on the same host. A repeat through the wrapper runs stages serially.

After saving your evidence, `bash tpe clean-lab` removes the disposable research containers, images and volumes. `bash tpe clean-service` deletes the separate demo PostgreSQL volumes. Neither command removes raw results or embedded database files. A new TPE_HOME gives a fresh demo without deleting any previous files.
