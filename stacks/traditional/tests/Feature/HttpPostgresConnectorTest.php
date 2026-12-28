<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\HttpPostgresConnector;
use Tests\TestCase;

final class HttpPostgresConnectorTest extends TestCase
{
    public function test_checkout_reuses_the_backend_but_discards_the_previous_requests_state(): void
    {
        $connector = new HttpPostgresConnector();
        $config = config('database.connections.pgsql');
        $config['application_name'] = 'connector-test'; // Isolate this persistent DSN from Laravel's connection.
        $config['timezone'] = 'Europe/Vilnius';
        $first = $connector->connect($config);
        self::assertSame('warehouse_test', $first->query('SELECT current_database()')->fetchColumn());
        $pid = $first->query('SELECT pg_backend_pid()')->fetchColumn();
        $timeout = $first->query('SHOW lock_timeout')->fetchColumn();

        try {
            $first->exec('CREATE TEMP TABLE checkout_probe (id int)');
            $first->exec("SET TIME ZONE 'Asia/Tokyo'");
            $first->exec($timeout === '7s' ? "SET lock_timeout = '8s'" : "SET lock_timeout = '7s'");
            self::assertTrue($first->query('SELECT pg_try_advisory_lock(42, pg_backend_pid())')->fetchColumn());
            $first->beginTransaction();
            $first->exec("INSERT INTO seed_markers (name) VALUES ('unfinished-request')");

            // Keep the first handle alive so its destructor cannot roll back on our behalf.
            $next = $connector->connect($config);
            self::assertSame($pid, $next->query('SELECT pg_backend_pid()')->fetchColumn());
            self::assertFalse($next->inTransaction());
            self::assertSame(0, $next->query(
                "SELECT count(*) FROM seed_markers WHERE name = 'unfinished-request'"
            )->fetchColumn());
            self::assertSame($timeout, $next->query('SHOW lock_timeout')->fetchColumn());
            self::assertSame($config['timezone'], $next->query('SHOW timezone')->fetchColumn());
            self::assertTrue($next->query("SELECT to_regclass('pg_temp.checkout_probe') IS NULL")->fetchColumn());
            self::assertSame(0, $next->query(
                "SELECT count(*) FROM pg_locks WHERE pid = pg_backend_pid() AND locktype = 'advisory'"
            )->fetchColumn());
        } finally {
            if ($first->inTransaction()) {
                $first->rollBack();
            }
            $first->exec('DISCARD ALL');
        }
    }
}
