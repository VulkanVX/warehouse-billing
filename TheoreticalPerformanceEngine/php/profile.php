<?php
// Sidecar profiling control only. Neither regular image uses this router.
$tpeStart = hrtime(true);
define('LARAVEL_START', microtime(true));
require '/srv/warehouse/vendor/autoload.php';
$tpeLoad = hrtime(true);
$app = require '/srv/warehouse/bootstrap/http.php';
$tpeReady = hrtime(true);
header_register_callback(static function () use ($tpeStart, $tpeLoad, $tpeReady) {
    $headers = hrtime(true);
    header('X-TPE-Ns: '.implode(',', [$tpeStart, $tpeLoad, $tpeReady, $headers, $headers]));
});
$app->handleRequest(Illuminate\Http\Request::capture());
