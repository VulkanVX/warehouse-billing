<?php

declare(strict_types=1);

// The controller remains available while the load runner drives the private HTTP workers.
chdir(dirname(__DIR__));
// Compress repeated row names and query text for browsers that support gzip.
ob_start('ob_gzhandler');
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

function answer(array $body, int $status = 200): never
{
    header('Content-Type: application/json');
    http_response_code($status);
    echo json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    exit;
}

$host = $_SERVER['HTTP_HOST'] ?? '';
if (! preg_match('/\A(?:127\.0\.0\.1|localhost)(?::\d+)?\z/', $host)
    || getenv('DB_HOST') !== 'sandbox' || getenv('DB_DATABASE') !== 'fixtures') {
    answer(['error' => 'Use the local demo stack.'], 403);
}
$path = $_SERVER['REQUEST_URI'];
$stack = getenv('TPE_DEMO') === '1' ? 'optimized' : 'traditional';
if ($_SERVER['REQUEST_METHOD'] === 'GET' && $path === '/comparison') {
    // Keep the direct report URL. Its only source is the offline demo.
    $html = file_get_contents('demo/index.html');
    $marker = '<template id="metrics-source">';
    $start = strpos($html, $marker);
    $end = $start === false ? false : strpos($html, '</template>', $start);
    if ($end === false) {
        answer(['error' => 'Comparison report unavailable.'], 404);
    }
    $start += strlen($marker);
    header("Content-Security-Policy: default-src 'none'; script-src 'unsafe-inline'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'");
    header('Content-Type: text/html; charset=UTF-8');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">',
        '<title>Traditional vs TPE</title></head><body class="nojs">',
        substr($html, $start, $end - $start), '</body></html>';
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'GET' && in_array($path, ['/ready', '/ready?stack=1'], true)) {
    // The standalone HTML can check readiness on demand. No session or customer data.
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    $peer = $origin === 'null';
    if ($peer) {
        // Standalone files can only read the public readiness bit and profile.
        header('Access-Control-Allow-Origin: '.$origin);
        header('Access-Control-Expose-Headers: X-Demo-Stack');
        header('Vary: Origin');
    }
    header('X-Demo-Stack: '.$stack);
    try {
        // Bound the connection wait on the single controller while PostgreSQL starts or is paused.
        $probe = new PDO('pgsql:host=sandbox;dbname=fixtures', 'presenter', getenv('DB_PASSWORD'), [
            PDO::ATTR_TIMEOUT => 2,
        ]);
        $probe->query('SELECT 1 FROM clients LIMIT 1');
        foreach ([8081, 8082] as $port) {
            $worker = @fsockopen('127.0.0.1', $port, timeout: 0.3);
            if (!$worker) {
                answer([], 503);
            }
            fclose($worker);
        }
        $extended = $path === '/ready?stack=1' || $peer;
        answer(['demo' => 'warehouse-billing'] + ($extended ? ['stack' => $stack] : []));
    } catch (Throwable) {
        answer([], 503);
    }
}
if ($_SERVER['REQUEST_METHOD'] === 'GET' && in_array($path, ['/', '/offline'], true)) {
    $html = file_get_contents('demo/index.html');
    if ($path === '/') {
        $html = str_replace('<!-- live controller -->',
            '<script>window.DB_LIVE=true;window.DB_STACK='.json_encode($stack).'</script>', $html);
        $html = str_replace('// Live inspector', file_get_contents('demo/trace.js'), $html);
        $html = str_replace('// Live load test', file_get_contents('demo/load.js'), $html);
    } else {
        // Only the recorded, backend-free view can be shown inside the local demo.
        header('X-Frame-Options: SAMEORIGIN');
    }
    header('Content-Type: text/html; charset=UTF-8');
    echo $html;
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ! in_array($path, ['/start', '/play', '/stop', '/load', '/progress', '/cancel', '/status'], true)) {
    answer(['error' => 'Unknown demo action.'], 404);
}
if (($_SERVER['HTTP_ORIGIN'] ?? '') !== 'http://'.$host || ($_SERVER['CONTENT_TYPE'] ?? '') !== 'application/json') {
    answer(['error' => 'Open the demo on localhost.'], 403);
}

try {
    $action = json_decode(file_get_contents('php://input', length: 65537), true, 12, JSON_THROW_ON_ERROR);
    $admin = new PDO('pgsql:host=sandbox;dbname=postgres', 'presenter', getenv('DB_PASSWORD'),
        $path === '/status' ? [PDO::ATTR_TIMEOUT => 2] : []);
    $id = $_SERVER['HTTP_X_SESSION'] ?? '';
    if ($path === '/status') {
        // A visible idle tab must not extend the session or trigger cleanup.
        $active = preg_match('/\A[0-9a-f]{32}\z/', $id)
            && $admin->query("SELECT to_regclass('sessions')")->fetchColumn()
            && $admin->query("SELECT 1 FROM sessions WHERE id = '$id'
                AND touched >= now() - interval '30 minutes'
                AND EXISTS (SELECT 1 FROM pg_database WHERE datname = 'demo_$id')")->fetchColumn();
        $status = ['active' => $active];
        if (($action['withStack'] ?? false) === true) {
            $status['stack'] = $stack;
        }
        answer($status);
    }
    $admin->exec('CREATE TABLE IF NOT EXISTS sessions (id text PRIMARY KEY, touched timestamptz DEFAULT now())');
    $admin->exec('CREATE TABLE IF NOT EXISTS load_runs (
        id text PRIMARY KEY REFERENCES sessions ON DELETE CASCADE,
        cancelled boolean NOT NULL DEFAULT false, progress json NOT NULL,
        updated_at timestamptz NOT NULL DEFAULT now()
    )');
    require 'demo/LoadTest.php';
    $expired = $admin->query("DELETE FROM sessions WHERE touched < now() - interval '30 minutes' RETURNING id");
    foreach ($expired->fetchAll(PDO::FETCH_COLUMN) as $old) {
        if (preg_match('/\A[0-9a-f]{32}\z/', $old)) {
            $admin->exec("DROP DATABASE IF EXISTS demo_$old WITH (FORCE)");
        }
    }
    if ($path === '/start') {
        if ($admin->query('SELECT count(*) FROM sessions')->fetchColumn() >= 12) {
            answer(['error' => 'End an open session or wait for idle sessions to expire.'], 429);
        }
        $id = bin2hex(random_bytes(16));
        $mode = $action['mode'] ?? '';
        if ($mode !== 'weekly') {
            $admin->exec("CREATE DATABASE demo_$id TEMPLATE fixtures");
        }
        $admin->exec("INSERT INTO sessions(id) VALUES ('$id')");
        if (in_array($mode, ['load', 'server-load', 'weekly'], true)) {
            try {
                if ($mode === 'weekly') {
                    // Fixed fixture and command. The browser never supplies a database or workload size.
                    LoadTest::launch($admin, $id, 10000, weekly: true);
                } else {
                    LoadTest::start($id, $action['kind'], $action['count']);
                    if ($mode === 'server-load') {
                        LoadTest::launch($admin, $id, $action['count']);
                    }
                }
            } catch (Throwable $e) {
                $admin->exec("DROP DATABASE IF EXISTS demo_$id WITH (FORCE)");
                $admin->exec("DELETE FROM sessions WHERE id = '$id'");
                throw $e;
            }
        }
        answer(['session' => $id]);
    }
    if (! preg_match('/\A[0-9a-f]{32}\z/', $id) ||
        ! $admin->exec("UPDATE sessions SET touched = now() WHERE id = '$id'")) {
        answer(['error' => 'Session expired. Restart to open a fresh warehouse.'], 409);
    }
    if ($path === '/stop') {
        $admin->exec("DROP DATABASE IF EXISTS demo_$id WITH (FORCE)");
        $admin->exec("DELETE FROM sessions WHERE id = '$id'");
        answer(['closed' => true]);
    }

    if ($path === '/progress') {
        answer(LoadTest::progress($admin, $id));
    }
    if ($path === '/cancel') {
        if (! $admin->exec("UPDATE load_runs SET cancelled = true WHERE id = '$id'")) {
            throw new InvalidArgumentException();
        }
        answer(['ok' => true]);
    }
    // Older, already-open tabs may still use /load. Never let them advance a server-run job.
    if ($admin->query("SELECT 1 FROM load_runs WHERE id = '$id'")->fetchColumn()) {
        throw new InvalidArgumentException();
    }

    require 'vendor/autoload.php';
    require 'demo/Trace.php';
    require 'demo/Playground.php';
    require 'demo/Payments.php';
    $app = require 'bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    config(['database.connections.pgsql.database' => 'demo_'.$id]);
    if ($path === '/load') {
        answer(LoadTest::batch($id));
    }
    answer((new Playground($id))->play($action));
} catch (InvalidArgumentException|JsonException|TypeError $e) {
    answer(['error' => 'Invalid demo input. Restart with the example warehouse.'], 400);
} catch (Throwable $e) {
    error_log(get_class($e).' in '.basename($e->getFile()).':'.$e->getLine().' ('.$e->getCode().')');
    answer(['error' => 'Demo action interrupted. Check the demo logs and restart.'], 500);
}
