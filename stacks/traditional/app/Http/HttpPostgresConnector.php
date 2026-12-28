<?php

declare(strict_types=1);

namespace App\Http;

use Illuminate\Database\Connectors\PostgresConnector;
use PDO;

/** One single-threaded HTTP worker, one fixed database, one request at a time. */
final class HttpPostgresConnector extends PostgresConnector
{
    public function createConnection($dsn, array $config, array $options): PDO
    {
        $options[PDO::ATTR_PERSISTENT] = true;
        $pdo = parent::createConnection($dsn, $config, $options);

        // Start clean even after an interrupted request. DISCARD ALL must run
        // outside a transaction and before Laravel sets timezone and search path.
        // Let any reset error fail the request before business SQL can execute.
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $pdo->exec('DISCARD ALL');

        return $pdo;
    }
}
