<?php

return [
    'default' => 'pgsql',
    'connections' => [
        'pgsql' => [
            'driver' => 'pgsql',
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '5432'),
            'database' => env('APP_ENV') === 'testing' ? 'warehouse_test' : env('DB_DATABASE', 'warehouse'),
            'username' => env('DB_USERNAME', 'warehouse'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => 'utf8',
            'prefix' => '',
            'search_path' => 'public',
            'timezone' => 'UTC',
            'sslmode' => env('DB_SSLMODE', 'prefer'),
            // These are one-shot statements. Bind natively in one round trip,
            // without creating and immediately deallocating a named statement.
            'options' => [PDO::PGSQL_ATTR_DISABLE_PREPARES => true],
        ],
    ],
];
