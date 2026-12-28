# Warehouse Billing · TPE

This folder is a complete standalone Laravel and PostgreSQL service. The resident PHP workers reuse Laravel. The weekly command can process two disjoint wallet groups at once. The adaptive scheduler reduces concurrency when the database is busy.

1. Start Docker with Linux containers and Compose 2.20 or newer. From the directory containing [compose.yaml](../compose.yaml), run `docker compose up`.
2. Open [client 2](http://127.0.0.1:8001/clients/2) once the API is healthy. This unauthenticated service binds to loopback. Use synthetic data and a fresh volume.
3. In a second terminal, run `docker compose exec app php artisan invoices:generate --json` to bill the sample orders, then `docker compose exec app php artisan billing:reconcile`.
4. Run `docker compose exec app php vendor/bin/phpunit`. For clean integration and restart checks use `sh scripts/smoke.sh` in a POSIX shell.
5. Stop with Ctrl+C and `docker compose down`. The database and application key persist.

This edition has its own Compose project name and database layout. Keep the two editions’ data volumes separate. The optional HTML comparison runs from the parent distribution.
