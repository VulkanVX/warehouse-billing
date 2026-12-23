<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../vendor/autoload.php';

$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing') || DB::scalar('SELECT current_database()') !== 'warehouse_test') {
    throw new RuntimeException('Run this helper only on warehouse_test.');
}

[$script, $id, $operation, $amount, $key] = $argv;
if ($operation === 'bill') {
    $kernel = $app->make(Kernel::class);
    $code = $kernel->call('invoices:generate', ['--json' => true]);
    echo json_encode([$code, json_decode($kernel->output(), true, flags: JSON_THROW_ON_ERROR)]);
    exit;
}

$read = $operation === 'read';
$request = Request::create(
    $read ? "/clients/$id" : "/clients/$id/$operation",
    $read ? 'GET' : 'POST',
    server: ['CONTENT_TYPE' => 'application/json', 'HTTP_IDEMPOTENCY_KEY' => $key],
    content: $read ? null : json_encode(['amount' => $amount]),
);
$response = $app->make(Illuminate\Contracts\Http\Kernel::class)->handle($request);
echo json_encode([$response->getStatusCode(), json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR)]);
