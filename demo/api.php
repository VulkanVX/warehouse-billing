<?php

declare(strict_types=1);

// Private loopback worker. Only the demo controller creates these identifiers.
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Http\Request;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Event;

chdir(dirname(__DIR__));
require 'vendor/autoload.php';
require 'demo/Trace.php';

$id = $_SERVER['HTTP_X_DEMO_DB'] ?? '';
$trace = $_SERVER['HTTP_X_DEMO_TRACE'] ?? '';
if (! preg_match('/\A[0-9a-f]{32}\z/', $id) || ! preg_match('/\A[0-9a-f]{32}\z/', $trace)) {
    http_response_code(404);
    exit;
}

$weekly = getenv('DB_HOST') === 'weekly-db';
$app = require 'bootstrap/http.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
if ($weekly) {
    // A cached HTTP worker belongs to one fixed database for its entire life.
    if (config('database.connections.pgsql.database') !== 'weekly_'.$id ||
        config('database.connections.pgsql.host') !== 'weekly-db' ||
        ! $app->configurationIsCached() || ! $app->bound('db.connector.pgsql')) {
        http_response_code(409);
        exit;
    }
} else {
    // The configuration snapshot contains the template name, never a user's
    // session. Select this request's database before opening a fresh connection.
    if (config('database.connections.pgsql.host') !== 'sandbox' || $app->bound('db.connector.pgsql')) {
        http_response_code(409);
        exit;
    }
    config(['database.connections.pgsql.database' => 'demo_'.$id]);
}
$log = new Trace();
if (! $weekly && $app->configurationIsCached()) {
    $log->record('Traditional · cached configuration · fresh database connection');
}
// Same fault boundary as RequestReplayTest. Only this private worker sees the switch.
if (! $weekly && isset($_SERVER['HTTP_X_DEMO_LOSE_ACK'])) {
    Event::listen(TransactionCommitting::class, function ($event) use ($log) {
        $event->connection->getPdo()->commit();
        $log->record('COMMIT confirmed by PDO · injected acknowledgement loss before Laravel sees success');
        $lost = new PDOException('Demo acknowledgement lost');
        $lost->errorInfo = ['08007'];
        throw $lost;
    });
}
Event::listen(RouteMatched::class, fn ($event) => $log->record('Laravel · '.$event->route->getActionName()));
$request = Request::capture();
$response = $kernel->handle($request);
$label = $request->getMethod().' '.$request->getRequestUri();
file_put_contents('/tmp/'.$trace, json_encode($log->finish($label, $response->getStatusCode(), ''), JSON_THROW_ON_ERROR));
$response->send();
$kernel->terminate($request, $response);
