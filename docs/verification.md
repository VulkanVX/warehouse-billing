# Verification

`sh scripts/smoke.sh` starts a separate temporary stack on a free port, checks the API and billing, runs the test suite, restarts the containers and checks that the data survived. It needs a POSIX host with Docker Compose and removes its own data afterwards.

## GitHub Actions and independent CI

The [workflow](../.github/workflows/test.yml) triggers on pushes, pull requests and manual dispatch. The job is restricted to public repositories and uses the standard `ubuntu-latest` runner, read-only repository access, no artifact uploads and no external caches. [GitHub describes this public runner use as free](https://docs.github.com/en/billing/concepts/product-billing/github-actions). A private fork can run the local procedure below.

On 24 December 2026 the repository had Actions enabled. The earlier workflow had no push trigger and the original run was absent from the run list. [Branch run 51632205187](https://github.com/VulkanVX/warehouse-billing/actions/runs/51632205187/job/159594025780) reproduced the startup failure before checkout. GitHub's job annotation reported an account lock due to billing. There were zero executed steps. The underlying payment issue was not available via the current account permissions. No billing settings changed.

Once the account owner resolves the restriction, dispatch the test workflow on the branch or use the next push. Add a hosted status badge only after a green run. A successful local run does not establish a GitHub result.

### Run locally

From a clean source tree, with Docker Compose 2.20 or later, Linux containers, network access for image and dependency downloads, and a POSIX shell, run

```sh
sh scripts/ci.sh
```

On Windows, use a WSL terminal with Docker integration. The scripts use unique project names, loopback ports allocated by Docker and fresh databases. Keep Compose file and project overrides unset. The test scripts remove only their own temporary projects on exit. The local procedure is also the command run by Actions.

1. Validate the default, demo-only and dual-demo Compose configurations and build the app. Wait for PostgreSQL, the migration and seeding job, then API health.
2. Run the HTTP and billing smoke checks, standard PHPUnit suites and the three scale datasets including replay. Recreate and reseed the throwaway test database.
3. Reconcile, restart PostgreSQL with the HTTP workers still running and check keyed replay. Restart the entire stack with its volumes and verify persistence, replay and reconciliation again.
4. Start the combined project on two fresh loopback ports. Verify that the gateway identifies Traditional at `/` and TPE at `/tpe/`. Bill the regular sample customers and save the API response for client 2. Check both demos for isolated sessions, real HTTP traces, simultaneous wallet waits, rollback on connection loss, post-commit recovery, replay, reset and closure.
5. Exercise the short scenarios with current and legacy controls. Check the two default workers, four-way load, committed receipts before polling, queued cancellation, stable reads, financial checks and trace timings. Cancel a weekly workload during setup and require its database and private workers to be gone before the terminal status is returned. Confirm that the regular client response still matches byte for byte.

Run the demo checks alone with `sh scripts/demo-smoke.sh`. To include the entire six-million-order run, use `WEEKLY_FULL=1 sh scripts/demo-smoke.sh`. This additionally checks full payment overlap, all three latency percentiles, HTTP trace examples and reconciliation. The [browser walkthrough](demo.md#weekly-billing-with-10000-payments) uses the same server job.

Check for exit status zero. Run [payment benchmarks](benchmark.md) and [the larger weekly workload](weekly-benchmark.md) separately, without competing CI work.

### Extended verification

Run `WEEKLY_FULL=1 sh scripts/ci.sh` to include the full weekly scenario in local CI. Allow several minutes and several GiB of free disk space. The regular CI path checks early cancellation and cleanup.

To measure the regular API separately, run `python3 scripts/weekly-benchmark.py ../weekly-results` from the project root with a new output directory. It sends 10,000 keyed HTTP payments during a due weekly command, restarts PostgreSQL and checks replay. [Reproduction steps and measurements](weekly-benchmark.md)

### Individual service checks

On a [running regular service](../README.md#start-the-service), run the commands below one at a time. Both test suites reset `warehouse_test`. The final command reads the application database without changing it.

```sh
docker compose exec app php artisan test
docker compose exec app php vendor/bin/phpunit tests/Scale
docker compose exec app php artisan billing:reconcile
```

## What the tests cover

- **Decision guide.** The demo smoke check compares live and offline guide data, verifies the decision fields and related links, checks that each recorded tour step has one explanation and compares the stated wallet limits with the billing constants.
- **One bad client never stops the rest.** 12 of 600 clients fail with each of eight database errors: overflow, duplicate, deadlock, lock, timeout, unreadable block, trigger rejection and corrupted row. The other 588 are billed, and the 12 are billed once the fault is gone.
- **Locked records.** With 20 orders locked by another session, 981 of 1,001 clients are billed and the 20 follow later. An order insert that hasn't committed delays neither top-ups, charges nor billing.
- **The weekly run.** A missed Monday is billed when the service returns. A finished week isn't repeated. Only failed clients are retried. Tests cover both daylight-saving transitions, missed weeks and a changed database connection before the checkpoint. A 501-client test interrupts billing after the first 100 settlements, posts a keyed credit and checks that recovery collects the remaining 401 once. A pending list of 205 clients commits in groups of 100, 100 and 5 while unrelated arrivals remain untouched.
- **Payments.** Two simultaneous charges can't overspend. A failure halfway through a payment undoes all of it. A dropped connection can produce HTTP 503. RequestReplayTest commits through PDO, injects a lost confirmation, reads the saved receipt on a new connection, changes the balance and then verifies byte-for-byte keyed replay for a debit, a credit with settlement and a decline.
- **Invoices.** An invoice with a wrong total or no orders can't be committed, and a billed order can't change.

## Historical manual crash exercises

These observations came with v1.0. They are separate from CI. The current procedure does not repeat the process or container failure campaign.

Run by hand against the Compose stack on Linux, with PHP 8.4 and PostgreSQL 17. `billing:reconcile` found no differences after the first four.

| What was broken | Result |
|---|---|
| Billing process killed after 2,500 of 20,000 clients | The next check billed the other 17,500. Nobody was billed twice. |
| One database process killed at the same point | Same result |
| Whole database stopped at the same point | It restarted by itself. Same result. |
| All database connections cut 41 times and the database crashed 3 times in 30 seconds, during 14,901 payment requests and 126 billing runs | Every accepted payment was recorded exactly once, and all wallets matched to the cent |
| Scheduler killed | The container restarted by itself |
| App and scheduler started before the database | The API answered 503 until the database was up, then worked normally |
| Monday's run missing from the database | The scheduler billed it 63 seconds later without help |
| A payment entered by hand on an unpaid invoice, then a full restart | The service started and logged a warning. 19,999 of 20,000 clients were billed. |
