<?php
declare(strict_types=1);

$token = (string) getenv('TPE_BEARER');
$http = ['timeout' => 4];
if ($token !== '') {
    $http['header'] = ['Authorization: Bearer '.$token];
}
$context = stream_context_create(['http' => $http]);
$body = @file_get_contents('http://127.0.0.1:8000/clients/1?limit=1&include_orders=0', false, $context);
exit($body === false ? 1 : 0);
