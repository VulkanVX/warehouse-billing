# Verify a deployment

[Start here](../../agents/README.md) · [Demo walkthrough](demo.md) · [Recovery](operations.md#when-something-goes-wrong) · [Benchmark](benchmark.md)

## Check the review package

The employer ZIP is a clean Git archive with a [short verification record](../verification.txt). Tests, CI, project tooling and agent guides are available in the full checkout. The [Project map](../../demo/index.html#architecture) shows the contents of both distributions.

Start the root project with `docker compose up`. In another terminal run `docker compose ps -a` and `docker compose exec app php artisan billing:reconcile`. The setup job exits with code 0 on success. Reconciliation checks persistent data without rewriting it. Try a [keyed payment and replay](operations.md#api-examples) or [a live load test](demo.md#try-concurrent-work).

## Test the default service in a full checkout

Use a second terminal beside [compose.yaml](../../compose.yaml) after the default API starts.

```sh
docker compose exec app php vendor/bin/phpunit
docker compose exec app php vendor/bin/phpunit tests/Scale
```

Both test suites use `warehouse_test` and check its name before clearing fixtures. Run one suite at a time.

## Test a standalone service in a full checkout

Each [standalone folder](../../agents/README.md#standalone-services) contains its own tests. From that folder run `docker compose up --build` and use the same test commands in another terminal. For a clean integration and restart check, run `sh scripts/smoke.sh` in the same folder.

For TPE, the equivalent commands from the repository root are

```sh
docker compose -f stacks/tpe/compose.yaml up -d --wait --build
docker compose -f stacks/tpe/compose.yaml exec app php vendor/bin/phpunit
docker compose -f stacks/tpe/compose.yaml exec app php vendor/bin/phpunit tests/Scale
docker compose -f stacks/tpe/compose.yaml exec app php artisan billing:reconcile
docker compose -f stacks/tpe/compose.yaml down
```

[Traditional](../../stacks/traditional/compose.yaml) uses port 8000 by default. Stop the root project before starting Traditional separately, or assign a different port with `BILLING_PORT`. [TPE](../../stacks/tpe/compose.yaml) defaults to 8001.

## Check both services and demos in a full checkout

Run from the repository root with a POSIX shell or WSL with Docker integration. No host PHP installation is required. Choose one command.

| Command | Coverage |
|---|---|
| `sh scripts/ci.sh` | Build, migrate and test Traditional and TPE separately, including smoke checks, PHPUnit, scale, saved responses and restarts. Then test both demos, gateway routing, traces, short load jobs and API isolation. |
| `WEEKLY_FULL=1 sh scripts/ci.sh` | The same checks plus the six-million-order exercise with 10,000 HTTP payments on each demo engine. Verifies overlap, invoice and journal totals and the regular account snapshot. |

The [CI script](../../scripts/ci.sh) creates temporary projects with dynamically allocated loopback ports. Cleanup removes their containers, local images and volumes. Allow several minutes and several GiB of free disk space for the full check. The tests cover process interruption, retries and database restarts. They cannot establish behavior under arbitrary hardware failures.

### Refresh the project map

In a full Git checkout, stage added, renamed and deleted paths first. The [generator](../../scripts/project-map.py) reads tracked paths, counts physical lines in the working files and applies `export-ignore` to distinguish the review ZIP from full source.

Run `python3 scripts/project-map.py` from the root after file or line-count changes, then stage `demo/index.html`. Use `python3 scripts/project-map.py --check` to detect drift without rewriting the demo.

## Ports and startup

Use `docker compose logs --tail 60` for startup errors. If 8000 or 8090 is busy, choose free ports before starting Compose. The example changes both.

```sh
BILLING_PORT=8002 DEMO_PORT=8091 docker compose up
```

In PowerShell use these commands.

```powershell
$env:BILLING_PORT = '8002'
$env:DEMO_PORT = '8091'
docker compose up
```

Then open [Traditional](http://127.0.0.1:8091/), [TPE](http://127.0.0.1:8091/tpe/) or [the API](http://127.0.0.1:8002/clients/2) directly. The standalone HTML checks 8090 by default.

## GitHub Actions and independent CI

In the full checkout, the [workflow](../../.github/workflows/test.yml) calls the same CI script on pushes, pull requests and manual dispatch for a public repository. An account restriction previously blocked GitHub-hosted jobs before checkout. The local commands above run independently of GitHub. Hosted status must be checked separately.
