# Verification

`sh scripts/smoke.sh` starts a separate temporary stack on a free port, checks the API and billing, runs the test suite, restarts the containers and checks that the data survived. It needs a POSIX host with Docker Compose and removes its own data afterwards.

## What the tests cover

- **One bad client never stops the rest.** 12 of 600 clients fail with each of eight database errors: overflow, duplicate, deadlock, lock, timeout, unreadable block, trigger rejection and corrupted row. The other 588 are billed, and the 12 are billed once the fault is gone.
- **Locked records.** With 20 orders locked by another session, 981 of 1,001 clients are billed and the 20 follow later. An order insert that hasn't committed delays neither top-ups, charges nor billing.
- **The weekly run.** A missed Monday is billed when the service returns. A finished week isn't repeated. Only failed clients are retried. An interrupted run is still owed. Summer and winter time are both checked.
- **Payments.** Two simultaneous charges can't overspend. A failure halfway through a payment undoes all of it. If the database connection drops while saving or committing, the API answers 503 and the retry pays once. A repeated `Idempotency-Key` returns the first reply.
- **Invoices.** An invoice with a wrong total or no orders can't be committed, and a billed order can't change.

## Crash tests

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

## Billing speed

Medians of five runs on the same Linux host, each with 100,000 orders. The timer covers the billing command only.

| Clients | Median | Result |
|---|---:|---|
| 10,000 with €10 each, owing €10 | 0.962 s | 10,000 paid |
| 10,000 with €9 each, owing €10 | 0.756 s | 10,000 open |
| One client with 100,000 one-cent orders | 0.542 s | One €1,000 payment |

Running the command again collects nothing. With one transaction per client instead of 500, the first case took about 18 seconds.
