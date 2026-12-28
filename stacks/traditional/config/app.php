<?php

return [
    'name' => 'Warehouse Billing',
    'env' => env('APP_ENV', 'local'),
    'debug' => false,
    'key' => env('APP_KEY') ?: (env('APP_KEY_FILE') ? trim(file_get_contents(env('APP_KEY_FILE'))) : null),
    'timezone' => 'UTC',
];
