<?php

declare(strict_types=1);

use App\Billing\WeeklyWorkers;
use Illuminate\Contracts\Console\Kernel;

if (PHP_SAPI !== 'cli' || getenv('TPE_WEEKLY') !== '1' || count($argv) !== 3) {
    exit(2);
}

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
WeeklyWorkers::serve((int) $argv[1], (int) $argv[2]);
