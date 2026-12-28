<?php

declare(strict_types=1);

use Local\LocalPostgres;

require __DIR__.'/../vendor/autoload.php';

// CI gives the address of its PostgreSQL 16 container. Otherwise the tests start one of their own.
$url = getenv('STOCKGUARD_TEST_DB_URL');
if ($url === false) {
    $postgres = LocalPostgres::start('test');
    register_shutdown_function($postgres->stop(...));
    $url = $postgres->url;
}

foreach ([
    'DB_URL' => $url,
    'APP_ENV' => 'testing',
    'APP_DEBUG' => 'true',
    'LOG_CHANNEL' => '"null"', // in quotes, or Laravel reads it as no value
    // Tests hold locks for as long as a slow machine needs to start its processes.
    'DB_LOCK_TIMEOUT' => '120s',
    'DB_IDLE_TRANSACTION_TIMEOUT' => '120s',
] as $name => $value) {
    putenv("{$name}={$value}");
    $_ENV[$name] = $_SERVER[$name] = $value;
}
