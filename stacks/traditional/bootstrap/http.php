<?php

use App\Http\HttpPostgresConnector;

// Both the regular API and the instrumented weekly workers use this entry point.
$app = require __DIR__.'/app.php';
if (PHP_SAPI === 'cli-server' && getenv('BILLING_REUSE_DB') === '1') {
    $app->bind('db.connector.pgsql', HttpPostgresConnector::class);
}

return $app;
