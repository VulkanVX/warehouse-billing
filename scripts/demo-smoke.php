<?php

declare(strict_types=1);

function check(bool $ok, string $test): void
{
    if (! $ok) {
        throw new RuntimeException($test);
    }
}

function callDemo(string $path, string $id = '', ?array $input = null, int $status = 200, ?string $from = null): array|string
{
    $origin = 'http://127.0.0.1:8090';
    $from ??= $origin;
    $ctx = stream_context_create(['http' => [
        'method' => $input === null ? 'GET' : 'POST',
        'header' => "Origin: $from\r\nContent-Type: application/json\r\nX-Session: $id\r\n",
        'content' => $input === null ? '' : json_encode((object) $input),
        'timeout' => 15,
        'ignore_errors' => true,
    ]]);
    $raw = file_get_contents($origin.$path, false, $ctx);
    check((int) explode(' ', $http_response_header[0])[1] === $status, "$path expected $status");
    if ($from === 'null') {
        check(in_array('Access-Control-Allow-Origin: null', $http_response_header, true) === ($path === '/ready'),
            'standalone HTML can read readiness only');
    }
    return $input === null ? $raw : json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
}

function checkTpeFixture(string $id, bool $weekly = false): void
{
    if (getenv('TPE_DEMO') !== '1') {
        return;
    }
    check((bool) preg_match('/\A[0-9a-f]{32}\z/', $id), 'fixture session ID');
    $dsn = $weekly ? 'pgsql:host=weekly-db;dbname=weekly_' : 'pgsql:host=sandbox;dbname=demo_';
    $db = new PDO($dsn.$id, 'presenter', getenv('DB_PASSWORD'));
    check((bool) $db->query("SELECT position('tpe.guard_keys' in prosrc) > 0
        FROM pg_proc WHERE oid = 'public.guard_invoice_links()'::regprocedure")->fetchColumn(),
        'TPE invoice guard installed in '.($weekly ? 'weekly fixture' : 'interactive session'));
    check((bool) $db->query("SELECT to_regclass('invoice_lines') IS NOT NULL AND to_regclass('arrival_hints') IS NOT NULL")->fetchColumn(), 'history and discovery tables present');
    if ($weekly) {
        check((bool) $db->query("SELECT current_setting('fsync') = 'on'
            AND current_setting('synchronous_commit') = 'on' AND current_setting('full_page_writes') = 'on'
            AND current_setting('wal_compression') = 'lz4'
            AND current_setting('wal_init_zero') = 'off' AND current_setting('wal_sync_method') = 'fdatasync'
            AND pg_size_bytes(current_setting('backend_flush_after')) = 256 * 1024
            AND pg_size_bytes(current_setting('bgwriter_flush_after')) = 256 * 1024
            AND pg_size_bytes(current_setting('shared_buffers')) = 96 * 1024 * 1024
            AND pg_size_bytes(current_setting('max_wal_size')) = 3::bigint * 1024 * 1024 * 1024
            AND pg_size_bytes(current_setting('wal_segment_size')) = 16 * 1024 * 1024")->fetchColumn(),
            'durable weekly PostgreSQL settings');
    }
}

function checkWorkers(int $expected): void
{
    foreach (range(8081, 8088) as $index => $port) {
        $socket = @fsockopen('127.0.0.1', $port, $errno, $error, 1);
        check(($socket !== false) === ($index < $expected), "expected $expected workers, check port $port");
        if ($socket !== false) {
            fclose($socket);
        }
    }
}

function weeklyLoad(bool $full = false): void
{
    $admin = new PDO('pgsql:host=weekly-db;dbname=postgres', 'presenter', getenv('DB_PASSWORD'));
    $id = callDemo('/start', input: ['mode' => 'weekly'])['session'];
    try {
        // Cancel before the large fixture is populated. Only the opt-in run loads all six million orders.
        $deadline = hrtime(true) + 60_000_000_000;
        do {
            check(hrtime(true) < $deadline, 'weekly fixture did not start seeding');
            usleep(25_000);
            $run = callDemo('/progress', $id, []);
            check($run['state'] === 'running' && in_array($run['phase'], ['queued', 'preparing', 'seeding'], true),
                'unexpected weekly phase '.$run['phase']);
        } while ($run['phase'] !== 'seeding');
        checkTpeFixture($id, weekly: true);
        if (! $full) {
            check(callDemo('/cancel', $id, [])['ok'] === true, 'weekly cancellation accepted');
        }
        callDemo('/play', $id, ['do' => 'books'], 400);
        callDemo('/load', $id, [], 400);

        $deadline = hrtime(true) + ($full ? 900 : 60) * 1_000_000_000;
        do {
            check(hrtime(true) < $deadline, 'weekly run timed out during '.$run['phase']);
            usleep($full ? 500_000 : 100_000);
            $run = callDemo('/progress', $id, []);
        } while ($run['state'] === 'running');

        // Inspect the maintenance database before /stop can clean up the session.
        $exists = $admin->prepare('SELECT EXISTS (SELECT FROM pg_database WHERE datname = ?)');
        $exists->execute(['weekly_'.$id]);
        check(! $exists->fetchColumn(), 'weekly database released before terminal result');
        checkWorkers(2);
        check($run['total'] === 10000 && $run['wallets_per_transaction'] === 100, 'weekly payment and wallet limits');
        if ($full) {
            check($run['state'] === 'complete' && $run['verified'] && $run['overlap']
                && $run['sent'] === 10000 && $run['paid'] === 150000, 'verified concurrent weekly run');
            $totals = $run['totals'];
            check($totals['receipts'] === 10000 && $totals['entries'] === 10000
                && $totals['invoices'] === 150000 && $totals['orders'] === 6000000
                && $totals['balance'] === '2400000.00' && $totals['collected'] === '600000.00', 'weekly totals');
            $times = $run['latencies'];
            sort($times, SORT_NUMERIC);
            check(count($times) === 10000 && $times[0] > 0 && $run['sample']['ms'] === $times[9999]
                && $run['latency'] === ['p50' => $times[4999], 'p95' => $times[9499], 'p99' => $times[9899]],
                'weekly latency percentiles and slowest request');
            foreach ([$run['examples']['charge'], $run['examples']['top-up'], $run['sample']] as $op) {
                $lockMs = array_column($op['events'], 'ms', 'label')[getenv('TPE_DEMO') === '1' ? 'Lock the client wallet' : 'Lock wallets in client order'];
                check(is_numeric($run['wallet_query_max_ms']) && $run['wallet_query_max_ms'] >= $lockMs,
                    'weekly maximum includes the example wallet query');
                $reply = json_decode($op['body'], true, flags: JSON_THROW_ON_ERROR);
                $events = array_column($op['events'], 'label');
                check($op['status'] === 200 && $op['posting']['after'] === $reply['balance']
                    && $op['posting']['key'] === 'weekly-'.$reply['client_id']
                    && in_array('BEGIN', $events, true) && in_array('COMMIT', $events, true),
                    'weekly request, committed wallet entry and receipt');
            }
        } else {
            check($run['state'] === 'stopped' && $run['sent'] === 0 && ($run['verified'] ?? false) === false,
                'cancelled weekly run stopped before payments');
        }
    } finally {
        callDemo('/stop', $id, []);
    }
}

function cancelQueuedLoad(string $active, int $deadline): void
{
    $id = callDemo('/start', input: ['mode' => 'server-load', 'kind' => 'wallet', 'count' => 100])['session'];
    try {
        // The second session stays queued across a full checkpoint of the first.
        $sent = callDemo('/progress', $active, [])['sent'];
        do {
            check(hrtime(true) < $deadline, 'waiting for active load to advance');
            $queued = callDemo('/progress', $id, []);
            check($queued['state'] === 'running' && $queued['queued'] && $queued['sent'] === 0, 'only one active load');
            usleep(100_000);
            $first = callDemo('/progress', $active, []);
            check($first['state'] === 'running', 'original load remains active');
        } while ($first['sent'] === $sent);

        check(callDemo('/cancel', $id, [])['ok'] === true, 'queued cancellation accepted');
        do {
            check(hrtime(true) < $deadline, 'queued cancellation timed out');
            usleep(100_000);
            $result = callDemo('/progress', $id, []);
        } while ($result['state'] === 'running');
        check($result['state'] === 'stopped' && $result['sent'] === 0 && $result['total'] === 100
            && $result['ms'] === 0 && $result['elapsed_ms'] === 0 && $result['totals'] === null
            && $result['latencies'] === [] && $result['sample'] === null
            && $result['worker_counts'] === [0, 0, 0, 0], 'queued cancellation processed no requests');
    } finally {
        callDemo('/stop', $id, []);
    }
    checkWorkers(4);
}

function failedLoadReleasesWorkers(): void
{
    $id = callDemo('/start', input: ['mode' => 'server-load', 'kind' => 'wallet', 'count' => 10000])['session'];
    try {
        check((bool) preg_match('/\A[0-9a-f]{32}\z/', $id), 'load session ID');
        // This fixture never charges client 2. A missing cent must fail the next checkpoint.
        $fixture = new PDO('pgsql:host=sandbox;dbname=demo_'.$id, 'presenter', getenv('DB_PASSWORD'));
        $fixture->exec('UPDATE clients SET balance_cents = balance_cents - 1 WHERE id = 2');
        unset($fixture);
        $deadline = hrtime(true) + 30_000_000_000;
        do {
            check(hrtime(true) < $deadline, 'failed load timed out');
            usleep(100_000);
            $run = callDemo('/progress', $id, []);
        } while ($run['state'] === 'running');
        check($run['state'] === 'failed' && empty($run['totals']['verified']), 'reject incorrect wallet totals');
        checkWorkers(2);
    } finally {
        callDemo('/stop', $id, []);
    }
}

function serverLoad(string $kind, string $balance, bool $cancel = false): void
{
    checkWorkers(2);
    $count = $cancel ? 10000 : 100;
    $id = callDemo('/start', input: ['mode' => 'server-load', 'kind' => $kind, 'count' => $count])['session'];
    try {
        $deadline = hrtime(true) + 45_000_000_000;
        if ($cancel) {
            // No browser traffic after /start. Observe committed receipts directly
            // to prove that even the second batch does not depend on a poll.
            check((bool) preg_match('/\A[0-9a-f]{32}\z/', $id), 'load session ID');
            $observer = new PDO('pgsql:host=sandbox;dbname=demo_'.$id, 'presenter', getenv('DB_PASSWORD'));
            while ($observer->query('SELECT count(*) FROM request_receipts')->fetchColumn() < 200) {
                check(hrtime(true) < $deadline, 'load must advance independently');
                usleep(100_000);
            }
            unset($observer);
            checkWorkers(4);
            cancelQueuedLoad($id, $deadline);
        }
        callDemo('/load', $id, [], 400);
        $sent = $ms = 0;
        $cancelled = false;
        do {
            check(hrtime(true) < $deadline, "$kind load timed out at $sent/$count");
            $run = callDemo('/progress', $id, []);
            check($run['total'] === $count && $run['sent'] >= $sent && $run['sent'] <= $count
                && $run['ms'] >= $ms && $run['elapsed_ms'] >= $run['ms'], "$kind cumulative progress");
            $sent = $run['sent'];
            $ms = $run['ms'];
            if ($run['state'] !== 'running') {
                break;
            }
            check(! isset($run['sample']) && ! isset($run['latencies']), 'compact progress while running');
            // Wait for multiple batches so a last-batch-only timing report cannot pass.
            if ($cancel && ! $cancelled && $sent >= 200) {
                check($run['totals']['receipts'] === $sent && ! $run['totals']['verified'], 'partial progress');
                check(callDemo('/cancel', $id, [])['ok'] === true, 'cancel accepted');
                $cancelled = true;
            }
            usleep(100_000);
        } while (true);

        check($cancel ? $cancelled && $run['state'] === 'stopped' && $sent < $count
            : $run['state'] === 'complete' && $sent === $count, "$kind load ended as ".$run['state']);
        checkWorkers(2);
        check($run['worker_counts'] === array_fill(0, 4, intdiv($sent, 4))
            && array_sum($run['worker_counts']) === $sent, "$kind distributed evenly across four workers");
        $totals = $run['totals'];
        $expected = $kind === 'repeat' ? intdiv($sent, 2) : $sent;
        check($totals['receipts'] === $expected && $totals['entries'] === $expected
            && $totals['balance'] === $balance && $totals['verified'] === ! $cancel, "$kind load totals");
        $times = $run['latencies'];
        check($ms > 0 && $run['elapsed_ms'] > 0 && count($times) === $sent && min($times) > 0, 'all HTTP timings');
        $sample = $run['sample'];
        $worker = getenv('TPE_DEMO') === '1'
            ? 'TPE · resident Laravel worker · original billing core'
            : 'Traditional · cached configuration · fresh database connection';
        check(in_array($worker, array_column($sample['events'], 'label'), true), 'private load worker');
        check($sample['status'] === 200 && $sample['kernel_ms'] > 0
            && abs($sample['ms'] - max($times)) < 0.001
            && in_array('COMMIT', array_column($sample['events'], 'label'), true), 'slowest HTTP trace');
        check(callDemo('/progress', $id, []) === $run, 'polling leaves results unchanged');
    } finally {
        callDemo('/stop', $id, []);
    }
    callDemo('/progress', $id, [], 409);
}

function checkDecisionGuide(string $offline, string $live): void
{
    check(preg_match('/^const data=(\{.*?\});\r?$/ms', $offline, $matches) === 1,
        'standalone tour and decision data');
    check(str_contains($live, $matches[0]), 'shared live and offline guide');
    $data = json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR);
    $byKey = $byStep = $tpe = [];
    foreach ($data['decisions']['groups'] as $group) {
        foreach ($group['items'] as $item) {
            $key = $item['key'];
            check(! isset($byKey[$key]), "unique decision $key");
            $byKey[$key] = $item;
            if (($group['scope'] ?? '') === 'tpe') {
                check($item['steps'] === [], 'TPE choices have no shared tour steps');
                $tpe[$key] = true;
            }
            foreach (['when', 'what', 'why', 'instead', 'trade'] as $field) {
                check(trim($item[$field]) !== '', "$key has $field");
            }
            foreach ($item['steps'] as $step) {
                check(! isset($byStep[$step]), "one decision for step $step");
                $byStep[$step] = $key;
            }
        }
    }
    check(isset($tpe['switch'], $tpe['tpe-priority'], $tpe['tpe-core'], $tpe['tpe-storage'],
        $tpe['tpe-recovery'], $tpe['tpe-debt'], $tpe['tpe-mix']), 'engine choices live in TPE decisions');
    foreach ($byKey as $item) {
        foreach ($item['related'] as $key) {
            check(isset($byKey[$key]), "related decision $key");
            check(isset($tpe[$item['key']]) || ! isset($tpe[$key]), 'shared explanations stay in the shared guide');
        }
    }
    foreach ([...$data['short'], ...$data['walk']] as $step) {
        check(isset($byStep[$step['id']]), 'recorded step has a Why link');
    }
    require_once __DIR__.'/../vendor/autoload.php';
    $weekly = App\Billing\WeeklyRun::WALLETS_PER_TRANSACTION;
    $manual = App\Billing\CandidateClients::PAGE_SIZE;
    check(str_contains($byKey['batch']['what'], "$weekly wallets")
        && str_contains($byKey['batch']['what'], "$manual-wallet"), 'weekly and manual limits in the guide');
}

$live = callDemo('/');
check(json_decode(callDemo('/ready'), true) === ['demo' => 'warehouse-billing'], 'standalone demo readiness');
$profile = getenv('TPE_DEMO') === '1' ? 'optimized' : 'traditional';
if ($profile === 'traditional') {
    $cache = '/srv/warehouse/storage/framework/demo-http.php';
    check(is_file($cache) && (fileperms($cache) & 0077) === 0, 'private configuration file');
}
if ($profile === 'optimized') {
    check(getenv('TPE_WEEKLY') === '1' && getenv('TPE_WEEKLY_WORKERS') === '2'
        && getenv('TPE_GUARD_KEYS') === '1' && getenv('TPE_PACED_HTTP') === '1', 'TPE demo settings');
}
foreach ([callDemo('/ready?stack=1'), callDemo('/ready', from: 'null')] as $probe) {
    check(json_decode($probe, true) === ['demo' => 'warehouse-billing', 'stack' => $profile], 'read-only stack discovery');
}
callDemo('/start', input: [], status: 403, from: 'null');
$offline = callDemo('/offline');
check(str_contains($live, 'window.DB_LIVE=true;window.DB_STACK="'.$profile.'"'), 'live engine');
$report = callDemo('/comparison');
check(substr_count($report, '<tr data-key=') === 4 * 49
    && ! str_contains($report, 'window.DB_LIVE'), 'direct report has all four workloads');
check(! str_contains($offline, 'window.DB_LIVE=true'), 'offline page');
check(str_contains($offline, "pre('docker compose up')")
    && str_contains($offline, 'docker compose -f compose.dual.yaml up --build'), 'standalone setup commands');
foreach ([$live, $offline] as $page) {
    check(str_contains($page, 'id="what-tpe"') && str_contains($page, 'Theoretical Performance Engine'), 'TPE guide');
    check(str_contains($page, 'id="stack-toggle" role="group" aria-label="Live billing engine" hidden')
        && str_contains($page, "('#stack-toggle').hidden=!live;")
        && str_contains($page, 'data-stack="optimized"') && str_contains($page, 'data-stack="traditional"'),
        'only the live controller reveals the engine selector');
    check(str_contains($page, 'id="offline-demo"') && str_contains($page, 'id="live-demo"'), 'both demo modes');
    check(str_contains($page, 'id="tour-progress"'), 'recorded tour progress');
    check(str_contains($page, 'data-scope="about">What is TPE?</button>')
        && str_contains($page, 'data-scope="map">Project map</button>')
        && str_contains($page, 'data-scope="shared">Shared decisions</button>')
        && str_contains($page, 'data-scope="tpe">TPE decisions</button>'), 'four guide views');
    check(substr_count($page, '<tr data-key=') === 4 * 49
        && str_contains($page, 'id="diff-source"') && str_contains($page, 'diff --git Traditional/')
        && str_contains($page, 'id="project-files"') && str_contains($page, 'id="system-flow"')
        && str_contains($page, 'id="project-map" aria-haspopup="dialog">Project map</button>') && str_contains($page, 'data-view="process"'),
        'self-contained project map and end-to-end flow');
}
checkDecisionGuide($offline, $live);
callDemo('/clients/1', status: 404);
callDemo('/start', input: [], status: 403, from: 'https://example.invalid');
callDemo('/play', input: [], status: 409);
$a = callDemo('/start', input: [])['session'];
$b = callDemo('/start', input: [])['session'];
check($a !== $b, 'independent sessions');
checkTpeFixture($a);
callDemo('/status', $a, [], 403, 'https://example.invalid');
check(callDemo('/status', $a, []) === ['active' => true], 'session online');
check(callDemo('/status', $a, ['withStack' => true]) === ['active' => true, 'stack' => $profile], 'live identity');
check(callDemo('/status', '', []) === ['active' => false], 'missing session stays offline');
$play = fn (array $input) => callDemo('/play', $a, $input);
$setup = ['do' => 'setup', 'example' => true];
$play($setup);
callDemo('/play', $b, $setup);
$bill = $play(['do' => 'time', 'to' => '2027-01-04 08:00']);
check($bill['reply']['runs'][0]['summary']['collected'] === '47.00', 'weekly command');
check($play(['do' => 'time', 'to' => '2027-01-04 08:05'])['reply']['runs'] === [], 'completed week is closed');
$credit = ['do' => 'http', 'method' => 'POST', 'path' => '/clients/2/top-up', 'key' => 'demo', 'body' => '{"amount":30}'];
$play(['do' => 'fault', 'name' => 'crash', 'on' => true]);
$broken = $play($credit);
check($broken['reply']['http'] === 503 && $broken['state']['clients'][1]['balance_cents'] === '5000'
    && ! $broken['state']['request_receipts'], 'injected database loss rolls back');
$paid = $play($credit);
check($paid['reply']['http'] === 200 && $paid['reply']['body']['balance'] === '0.00', 'credit and settlement');
check(in_array('COMMIT', array_column($paid['trace'][0]['events'], 'label'), true), 'commit in HTTP trace');
$trace = array_column($paid['trace'][0]['events'], 'label');
if ($profile === 'optimized') {
    check(in_array('TPE · resident Laravel worker · original billing core', $trace, true)
        && in_array('Lock the client wallet', $trace, true) && in_array('Check saved reply', $trace, true)
        && in_array('Save reply', $trace, true), 'resident worker records wallet lock, receipt read and receipt write');
} else {
    check(in_array('Traditional · cached configuration · fresh database connection', $trace, true),
        'interactive Traditional worker');
}
$again = $play($credit);
check($paid['trace'][0]['body'] === $again['trace'][0]['body'] && $paid['state'] === $again['state'], 'exact replay');
check(! $play(['do' => 'books'])['reply']['violations'], 'reconciliation');
$charge = ['do' => 'http', 'method' => 'POST', 'path' => '/clients/1/charge', 'key' => 'one', 'body' => '{"amount":1}'];
$lost = $play($charge + ['loseAck' => true]);
check($lost['reply']['http'] === 503 && $lost['state']['clients'][0]['balance_cents'] === '6400', 'lost confirmation after commit');
$replay = $play($charge);
check($replay['reply']['http'] === 200 && $replay['state'] === $lost['state'], 'one debit after retry');
$race = callDemo('/play', $b, ['do' => 'twice', 'client' => 1, 'keys' => ['a', 'b'], 'amount' => '80']);
$statuses = array_column($race['reply']['replies'], 'http');
sort($statuses);
check($statuses === [200, 409] && $race['state']['clients'][0]['balance_cents'] === '2000', 'concurrent charges');
check(str_starts_with($race['trace'][0]['events'][0]['label'], '2 PostgreSQL sessions'), 'simultaneous lock waits');
check(empty($race['state']['invoices']) && $race['state']['clients'][1]['balance_cents'] === '5000', 'session isolation');
// The same key and customer exist in two different playgrounds. Alternate the
// sessions on the same worker and verify that each replays only its own debit.
$other = callDemo('/play', $b, $charge);
check($other['reply']['http'] === 200 && $other['reply']['body']['balance'] === '19.00', 'isolated receipt namespace');
check($play($charge)['state'] === $replay['state'], 'original session unchanged after switch');
check(callDemo('/play', $b, $charge)['state'] === $other['state'], 'second session replay after switch');
$reset = $play($setup)['state'];
check($reset['clients'][1]['balance_cents'] === '5000', 'reset');
foreach (['mixed' => '10000.00', 'repeat' => '10000.50', 'wallet' => '9999.00'] as $kind => $balance) {
    $load = callDemo('/start', input: ['mode' => 'load', 'kind' => $kind, 'count' => 100])['session'];
    callDemo('/progress', $load, [], 400);
    callDemo('/cancel', $load, [], 400);
    $part = callDemo('/load', $load, []);
    check($part['totals']['verified'] && $part['totals']['balance'] === $balance, "load balances for $kind");
    check($part['totals']['receipts'] === ($kind === 'repeat' ? 50 : 100), 'load deduplication');
    check(count($part['latencies']) === 100 && ! isset($part['state']), 'bounded result');
    check($part['sample']['status'] === 200 && $part['sample']['kernel_ms'] > 0, 'sample trace');
    callDemo('/load', $load, [], 400);
    callDemo('/stop', $load, []);
    serverLoad($kind, $balance);
}
serverLoad('mixed', '10000.00', cancel: true);
failedLoadReleasesWorkers();
weeklyLoad();
if (getenv('WEEKLY_FULL') === '1') {
    weeklyLoad(full: true);
}
callDemo('/load', $a, [], 400);
callDemo('/progress', $a, [], 400);
callDemo('/cancel', $a, [], 400);
check($play(['do' => 'books'])['state'] === $reset, 'loads leave the playground alone');
callDemo('/stop', $a, []);
check(callDemo('/status', $a, []) === ['active' => false], 'closed session stays closed');
callDemo('/play', $a, $setup, 409);
callDemo('/stop', $b, []);
echo "Live demo, isolation, SQL traces, billing, recovery, replay, lock contention and load tests passed.\n";
