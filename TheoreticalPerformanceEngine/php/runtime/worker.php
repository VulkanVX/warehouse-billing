<?php
declare(strict_types=1);

use App\Http\ApiErrors;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Request as Incoming;
use Workerman\Protocols\Http\Response as Outgoing;
use Workerman\Timer;
use Workerman\Worker;

require __DIR__.'/vendor/autoload.php';

$port = (int) getenv('TPE_DEMO_PORT');
if ($port && ($port < 8081 || $port > 8088 || getenv('TPE_DEMO') !== '1' ||
    !in_array(getenv('DB_HOST'), ['sandbox', 'weekly-db'], true))) {
    throw new RuntimeException('Invalid demo worker configuration');
}
Worker::$pidFile = "/tmp/tpe-$port.pid";
Worker::$logFile = '/tmp/tpe.log';
TcpConnection::$defaultMaxPackageSize = 65536;
$server = new Worker($port ? "http://127.0.0.1:$port" : 'http://0.0.0.0:8000', ['socket' => ['backlog' => 256]]);
$server->count = $port ? 1 : max(1, min(32, (int) getenv('TPE_WORKERS')));
$server->name = 'Warehouse Billing';
$server->onConnect = static function (TcpConnection $connection) use ($server): void {
    if (count($server->connections) > 256) {
        $connection->close();
        return;
    }
    $connection->context->deadline = hrtime(true) + 10_000_000_000;
};
$server->onBufferFull = static fn (TcpConnection $c) => $c->pauseRecv();
$server->onBufferDrain = static fn (TcpConnection $c) => $c->resumeRecv();

function deny(TcpConnection $connection, int $status): void
{
    $auth = $status === 401;
    $headers = ['Content-Type' => 'application/problem+json', 'Cache-Control' => 'no-store', 'Connection' => 'close'];
    if ($auth) {
        $headers['WWW-Authenticate'] = 'Bearer';
    }
    $code = $auth ? 'unauthorized' : 'forbidden';
    $connection->end(new Outgoing($status, $headers, json_encode([
        'type' => 'urn:warehouse:'.$code, 'title' => ucfirst($code), 'status' => $status, 'code' => $code,
    ], JSON_THROW_ON_ERROR)));
}

// Boot after fork. Every process owns its Laravel kernel and database handles.
// This worker executes a single synchronous kernel call at a time.
$server->onWorkerStart = static function (Worker $worker) use ($port): void {
    // Let the scheduler notice active HTTP connections without changing any payment query.
    if (!getenv('PGAPPNAME')) {
        putenv('PGAPPNAME=warehouse-http');
    }
    define('LARAVEL_START', microtime(true));
    require '/srv/warehouse/vendor/autoload.php';
    $app = require '/srv/warehouse/bootstrap/http.php';
    $kernel = $app->make(Kernel::class);
    $demo = null;
    if ($port) {
        require '/srv/warehouse/demo/RuntimeObserver.php';
        $kernel->bootstrap();
        $demo = new RuntimeObserver($port);
    }
    $token = (string) getenv('TPE_BEARER');
    Timer::add(1, static function () use ($worker): void {
        $now = hrtime(true);
        foreach ($worker->connections as $connection) {
            if (($connection->context->deadline ?? PHP_INT_MAX) <= $now) {
                $connection->destroy();
            }
        }
    });
    $worker->onMessage = static function (TcpConnection $connection, Incoming $wire) use ($app, $kernel, $token, $demo): void {
        $host = strtolower($wire->header('host', ''));
        $origin = $wire->header('origin');
        if (($host === '' ? $wire->protocolVersion() !== '1.0' :
            !preg_match('/\A(?:127\.0\.0\.1|localhost|\[::1\])(?::[0-9]{1,5})?\z/', $host))
            || ($origin !== null && ($host === '' || strtolower($origin) !== 'http://'.$host))
            || str_starts_with($wire->uri(), '//')) {
            deny($connection, 403);
            return;
        }
        if ($token !== '' && !hash_equals('Bearer '.$token, $wire->header('authorization', ''))) {
            deny($connection, 401);
            return;
        }
        unset($connection->context->deadline);
        if ($demo && !$demo->begin($wire)) {
            deny($connection, 403);
            return;
        }
        $request = Request::create($wire->uri(), $wire->method(), [], [], [], [
            'REMOTE_ADDR' => $connection->getRemoteIp(),
            'REMOTE_PORT' => $connection->getRemotePort(),
            'SERVER_PORT' => 8000,
            'SCRIPT_NAME' => '/index.php',
            'SCRIPT_FILENAME' => '/srv/warehouse/public/index.php',
        ], $wire->rawBody());
        // Retain original raw JSON, Content-Type and duplicate-key semantics.
        // bootstrap/app.php disables the method override before routing.
        $input = $wire->header();
        unset($input['authorization']);
        $request->headers->replace($input);
        $response = $kernel->handle($request);
        try {
            $kernel->terminate($request, $response);
            foreach ($app['db']->getConnections() as $name => $db) {
                if ($response->isServerError()) {
                    // Preserve the original status and correlation ID before touching a dead PDO.
                    $app['db']->purge($name);
                    continue;
                }
                $pdo = $db->getRawPdo();
                if ($db->transactionLevel() || ($pdo instanceof PDO && $pdo->inTransaction())) {
                    // A dirty handle cannot be reused or justify an HTTP success.
                    $app['db']->purge($name);
                    throw new PDOException('Unexpected transaction state');
                }
                $db->forgetRecordModificationState();
                $db->resetTotalQueryDuration();
            }
        } catch (Throwable $error) {
            $app['db']->purge();
            $response = ApiErrors::render($error);
        } finally {
            $app->forgetScopedInstances();
            $app->forgetInstance('request');
            Facade::clearResolvedInstances();
        }

        $demo?->finish($request, $response);
        $headers = [];
        foreach ($response->headers->allPreserveCaseWithoutCookies() as $name => $values) {
            $headers[$name] = implode(', ', $values);
        }
        $close = $wire->protocolVersion() === '1.0' || strtolower($wire->header('connection', '')) === 'close';
        $headers['Connection'] = $close ? 'close' : 'keep-alive';
        $message = new Outgoing($response->getStatusCode(), $headers, $response->getContent());
        if ($close) {
            $connection->end($message);
        } else {
            $connection->context->deadline = hrtime(true) + 15_000_000_000;
            $connection->send($message);
        }
    };
};
if ($port) {
    // LoadWorkers already supervises one child per private listener. A second
    // process manager would outlive the one-second cleanup deadline on failure.
    Worker::$eventLoopClass = Workerman\Events\Select::class;
    Worker::$globalEvent = new Workerman\Events\Select();
    Timer::init(Worker::$globalEvent);
    $server->run();
    Worker::$globalEvent->run();
} else {
    Worker::runAll();
}
