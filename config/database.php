<?php

return [
    'default' => 'pgsql',

    'connections' => [
        'pgsql' => [
            'driver' => 'pgsql',
            'url' => env('DB_URL', 'postgresql://postgres@127.0.0.1:5432/stockguard'),
            'charset' => 'utf8',
            'prefix' => '',
            'search_path' => env('DB_SCHEMA', 'public'),
            'application_name' => env('DB_APPLICATION_NAME', 'stockguard'),
            // Sent when the connection opens, so they cost no extra round trip.
            'server_options' => [
                // A request that waits longer than this for a lock gets a 503 and can be sent again.
                'lock_timeout' => env('DB_LOCK_TIMEOUT', '5s'),
                // Frees the locks of a client that vanished in mid-transaction without closing its connection.
                'idle_in_transaction_session_timeout' => env('DB_IDLE_TRANSACTION_TIMEOUT', '10s'),
            ],
        ],
    ],

    'migrations' => ['table' => 'migrations', 'update_date_on_publish' => false],
];
