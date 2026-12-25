<?php
declare(strict_types=1);

use App\Accounts\Charge;
use Illuminate\Contracts\Console\Kernel;

if (PHP_SAPI !== 'cli' || getenv('TPE_PRIVATE_STUDY') !== '1' || getenv('DB_HOST') !== 'db') {
    exit(2);
}
require '/srv/warehouse/vendor/autoload.php';
$app = require '/srv/warehouse/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$charge = $app->make(Charge::class);
foreach (file('php://stdin', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    [$client, $key] = explode("\t", $line);
    $id = (int) $client;
    $start = hrtime(true);
    $receipt = $charge->execute($id, 1, $key);
    $end = hrtime(true);
    if ($receipt->status !== 200) {
        throw new RuntimeException('Unexpected result');
    }
    echo "$client\t$key\t$start\t$end\t".$receipt->body."\n";
}
