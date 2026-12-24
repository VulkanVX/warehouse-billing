<?php

declare(strict_types=1);

// No listener or permanent queue. The controller starts one runner per isolated load session.
$id = $argv[1] ?? '';
if (PHP_SAPI !== 'cli' || getenv('DB_HOST') !== 'sandbox' || ! preg_match('/\A[0-9a-f]{32}\z/', $id)) {
    exit(1);
}

$admin = new PDO('pgsql:host=sandbox;dbname=postgres', 'presenter', getenv('DB_PASSWORD'));
try {
    require 'vendor/autoload.php';
    require 'demo/Payments.php';
    require 'demo/LoadTest.php';
    require 'demo/LoadWorkers.php';
    $app = require 'bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    config(['database.connections.pgsql.database' => 'demo_'.$id]);
    LoadWorkers::run($admin, $id);
} catch (Throwable $e) {
    // Preserve the last confirmed batch. Never mark incomplete totals as verified.
    error_log('Demo load interrupted in '.basename($e->getFile()).':'.$e->getLine().' ('.$e->getCode().')');
    $admin->prepare("UPDATE load_runs SET progress = progress::jsonb || '{\"state\":\"failed\"}'::jsonb
        WHERE id = ?")->execute([$id]);
    exit(1);
}
