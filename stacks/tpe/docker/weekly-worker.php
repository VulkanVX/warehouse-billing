<?php

declare(strict_types=1);

use App\Billing\WeeklyWorkers;
use Illuminate\Container\Container;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Support\Facades\DB;

if (PHP_SAPI !== 'cli' || getenv('TPE_WEEKLY') !== '1' || count($argv) !== 3) {
    exit(2);
}

require __DIR__.'/../vendor/autoload.php';
// The helper only runs the existing InvoiceBatch. In the environment-based
// Docker deployment it needs Laravel's database manager, not an Artisan kernel.
// If configuration might come from a file, let the normal kernel resolve it.
try {
    $base = dirname(__DIR__);
    if (getenv('DB_HOST') && getenv('DB_DATABASE') && ! getenv('APP_CONFIG_CACHE')
        && ! is_file($base.'/bootstrap/cache/config.php') && ! is_file($base.'/.env')
        && ! is_file($base.'/.env.'.getenv('APP_ENV'))) {
        $database = require $base.'/config/database.php';
        $manager = new Manager(Container::getInstance());
        $manager->addConnection($database['connections'][$database['default']], $database['default']);
        $db = $manager->getDatabaseManager();
        $db->setDefaultConnection($database['default']);
        DB::swap($db);
    } else {
        $app = require $base.'/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
    }
    WeeklyWorkers::serve((int) $argv[1], (int) $argv[2]);
} catch (Throwable) {
    // EOF or a nonzero exit leaves the week pending. Never emit bindings or
    // connection details into the reply channel or the scheduler log.
    fwrite(STDERR, "Weekly helper stopped. Check the pending run and reconcile.\n");
    exit(1);
}
