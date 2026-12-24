<?php

use App\Http\HttpPostgresConnector;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

require __DIR__.'/../vendor/autoload.php';

$app = require __DIR__.'/../bootstrap/app.php';
if (PHP_SAPI === 'cli-server' && getenv('BILLING_REUSE_DB') === '1') {
    $app->bind('db.connector.pgsql', HttpPostgresConnector::class);
}
$app->handleRequest(Request::capture());
