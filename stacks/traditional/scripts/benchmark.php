<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

if (getenv('BENCHMARK_DEMO') !== '1') {
    throw new RuntimeException('Run sh scripts/benchmark.sh on a disposable project.');
}

// Each worker has at most one payment outstanding. EOF from the parent drains
// the last request, including slow responses that finish after billing ends.
function payments(int $worker): void
{
    stream_set_blocking(STDIN, false);
    $samples = [];
    $operation = $worker % 2 ? 'charge' : 'top-up';
    for ($i = $worker; ! feof(STDIN); $i += 4) {
        // A coprime stride visits all 10,000 wallets before repeating.
        $id = 1 + ($i * 7919) % 10000;
        $url = "http://127.0.0.1:8000/clients/$id/$operation";
        $context = stream_context_create(['http' => [
            'method' => 'POST', 'timeout' => 10, 'follow_location' => 0,
            'header' => "Content-Type: application/json\r\nIdempotency-Key: bench-$i\r\n",
            'content' => '{"amount":"0.01"}',
        ]]);
        $start = hrtime(true);
        $response = file_get_contents($url, false, $context);
        $samples[] = [$start, hrtime(true) - $start];
        if ($response === false || explode(' ', $http_response_header[0])[1] !== '200'
            || json_decode($response, true, flags: JSON_THROW_ON_ERROR)['client_id'] !== $id) {
            throw new RuntimeException("Payment failed for $id");
        }
        if ($i === $worker) {
            echo "ready\n";
        }
        fread(STDIN, 1);
    }
    echo json_encode($samples, JSON_THROW_ON_ERROR);
}

if ($argv[1] === 'worker') {
    payments((int) $argv[2]);
    exit;
}

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$workers = [];
foreach (range(0, 3) as $worker) {
    $process = proc_open([PHP_BINARY, __FILE__, 'worker', $worker], [
        ['pipe', 'r'], ['pipe', 'w'], STDERR,
    ], $pipes);
    $workers[] = [$process, $pipes[0], $pipes[1]];
}
foreach ($workers as [, , $out]) {
    if (fgets($out) !== "ready\n") {
        throw new RuntimeException('Payment worker failed to start.');
    }
}
$start = hrtime(true);
$status = Artisan::call('invoices:generate', ['--json' => true]);
$end = hrtime(true);
foreach ($workers as [, $in]) {
    fclose($in);
}

$samples = [];
$count = $net = 0;
foreach ($workers as $worker => [$process, , $out]) {
    $raw = stream_get_contents($out);
    fclose($out);
    if (proc_close($process) !== 0) {
        throw new RuntimeException('Payment worker failed.');
    }
    foreach (json_decode($raw, true, flags: JSON_THROW_ON_ERROR) as [$sent, $elapsed]) {
        $count++;
        $net += $worker % 2 ? -1 : 1;
        if ($sent >= $start && $sent < $end) {
            $samples[] = [$worker, ($sent - $start) / 1e6, $elapsed / 1e6];
        }
    }
}

$bill = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
if ($status !== 0 || $bill['issued'] !== 10000 || $bill['paid'] !== 10000 || $bill['collected'] !== '100000.00'
    || DB::table('orders')->whereNotNull('invoice_id')->count() !== 100000
    || DB::table('request_receipts')->count() !== $count
    || DB::table('wallet_entries')->whereIn('kind', ['charge', 'top-up'])->count() !== $count
    || (int) DB::table('clients')->sum('balance_cents') !== 10000000 + $net
    || Artisan::call('invoices:generate', ['--json' => true]) !== 0
    || json_decode(Artisan::output(), true)['collected'] !== '0.00'
    || Artisan::call('billing:reconcile') !== 0 || count($samples) < 100) {
    throw new RuntimeException('Round failed checks: '.Artisan::output());
}

$latencies = array_column($samples, 2);
sort($latencies);
$summary = ['round' => (int) $argv[1], 'billing_ms' => ($end - $start) / 1e6,
    'accepted' => $count, 'measured' => count($latencies)];
foreach ([50, 95, 99] as $p) {
    $summary["p{$p}_ms"] = $latencies[(int) ceil($p * count($latencies) / 100) - 1];
}
fwrite(STDERR, json_encode($summary)."\n");
echo json_encode($summary + ['samples' => $samples], JSON_THROW_ON_ERROR)."\n";
