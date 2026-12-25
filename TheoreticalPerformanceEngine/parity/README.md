# Exercise the original Laravel tests against the SQL writer

From the TPE directory, in a **dedicated disposable** local stack, run the following commands. Use the same TPE_HOME as the other lab tools.

```sh
bash stack init
bash parity/run.sh
```

The runner uses temporary Compose containers attached to the existing lab database. It explicitly selects `warehouse_test`, checks that name, migrates it, and installs the same `sql/post.sql` as the native service. The original TestCase truncates test fixtures between examples. Do not run another PHPUnit process against that project concurrently.

* `bash parity/run.sh charge` runs the entire original Unit and Feature suites with the charge path delegated to `tpe.post`. Top-ups still use the original PHP implementation.
* `bash parity/run.sh lock` runs just the two-session regression with both top-up implementations. A separate connection holds the €80 oldest invoice. A €10 credit makes €50 into €60 without touching the locked invoice or jumping ahead to the €5 invoice. Replaying the same credit is harmless. After the lock releases, the next €20 pays only the oldest invoice.
* `bash parity/run.sh both` routes both writes through `tpe.post`. One implementation-specific Laravel listener counts statements containing the text `'settlement'`. It cannot see nested PL/pgSQL statements. This pass explicitly excludes that observer, reproduces its scenario with a PostgreSQL statement counter, and tests outer rollback separately. The original listener still runs unmodified in the charge pass.

Both variants retain the actual Laravel controller, Request and Receipt classes, service container, transactions, locks, savepoints, retry policy, commit callbacks, concurrent PHP helper processes, invoice generation, scheduler and reconciliation. The original payment classes are overlaid by read-only test mounts in those containers. The runner requires an observed increase in completed calls to `tpe.post` on the test database. Counter deltas count executed SQL statements, including those later rolled back.

These checks specifically test posting logic under the original service transaction boundaries. The test bridge deliberately keeps the outer client lock and Laravel transaction before the function takes the same lock again. It adds database exchanges, so use the real HTTP profiles for performance measurements. The B adapter's persistent connection, native HTTP, asynchronous protocol completion and embedded engine require their own end-to-end checks.
