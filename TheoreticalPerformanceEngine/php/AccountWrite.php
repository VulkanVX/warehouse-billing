<?php
declare(strict_types=1);

namespace App\Accounts;

use Closure;
use PDOException;

// Mounted only in the B container. Laravel still routes, validates and renders.
// This private persistent connection never runs arbitrary statements or BEGIN.
final readonly class AccountWrite
{
    public function run(int $id, string $operation, int $cents, ?string $key, Closure $apply): Receipt
    {
        $db = null;
        $error = static function (string $state) use (&$db): never {
            // Recover only the socket for a subsequent request. Never resend an
            // operation whose commit is unknown. A stale persistent connection
            // would also emit a second error during PHP request shutdown.
            if ($db && (pg_connection_status($db) !== PGSQL_CONNECTION_OK ||
                pg_transaction_status($db) !== PGSQL_TRANSACTION_IDLE)) {
                @pg_connection_reset($db);
            }
            $e = new PDOException('Posting unavailable');
            $e->errorInfo = [$state];
            throw $e;
        };
        $db = @pg_pconnect('host=db dbname=warehouse user=warehouse password=local-demo-password connect_timeout=3 application_name=tpe_b options=\'-c lock_timeout=4000 -c statement_timeout=60000\'');
        // A restart may have closed a socket while this worker was idle.
        // Consume buffered input without issuing SQL before sending any money command.
        if ($db && (!@pg_consume_input($db) || pg_connection_status($db) !== PGSQL_CONNECTION_OK)) {
            if (!@pg_connection_reset($db)) {
                $error('08006');
            }
        }
        if (!$db || pg_transaction_status($db) !== PGSQL_TRANSACTION_IDLE) {
            $error('08006');
        }
        // pg_send_execute uses the prepared name. Drain through ReadyForQuery.
        // Prepare only after PostgreSQL positively confirms the name is absent.
        $params = [$id, $operation, $cents, $key];
        for ($try=0; $try<2; $try++) {
            if (!@pg_send_execute($db, 'tpe_post', $params)) {
                $error('08006');
            }
            $res = @pg_get_result($db);
            $state = $res ? pg_result_error_field($res, PGSQL_DIAG_SQLSTATE) : '08006';
            $extra = @pg_get_result($db);
            if ($extra || pg_connection_status($db) !== PGSQL_CONNECTION_OK ||
                pg_transaction_status($db) !== PGSQL_TRANSACTION_IDLE) {
                $error('08006');
            }
            if ($state === '26000' && $try === 0) {
                if (!@pg_prepare($db, 'tpe_post', 'SELECT * FROM tpe.post($1,$2,$3,$4)')) {
                    $error('08006');
                }
                continue;
            }
            if (!$res || pg_result_status($res) !== PGSQL_TUPLES_OK || pg_num_rows($res) !== 1) {
                $error($state ?: '08006');
            }
            [$status,$body] = pg_fetch_row($res);
            return new Receipt((int)$status, $body);
        }
        $error('08006');
    }
}
