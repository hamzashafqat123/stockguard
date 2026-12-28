<?php

declare(strict_types=1);

/*
 * Starts everything the demo needs: PostgreSQL, the web server and the sweeper. Ctrl+C stops them again.
 * Set DB_URL to use a PostgreSQL server of your own instead of the local copy.
 */

use Local\LocalPostgres;
use Symfony\Component\Process\Process;

chdir(dirname(__DIR__));
require 'vendor/autoload.php';

$port = (int) (getenv('PORT') ?: 8305);
$children = [];
$stopping = false;
$stop = function () use (&$stopping): void {
    $stopping = true;
};
if (function_exists('sapi_windows_set_ctrl_handler')) {
    sapi_windows_set_ctrl_handler($stop);
} elseif (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGINT, $stop);
    pcntl_signal(SIGTERM, $stop);
}

if (@fsockopen('127.0.0.1', $port, timeout: 1)) {
    fwrite(STDERR, "Port {$port} is already in use. Choose another one with the PORT environment variable.\n");
    exit(1);
}

$postgres = getenv('DB_URL') ? null : LocalPostgres::start('demo');
try {
    $environment = ['APP_ENV' => 'local', 'LOG_CHANNEL' => 'stderr'] + ($postgres ? ['DB_URL' => $postgres->url] : []);
    (new Process([PHP_BINARY, 'artisan', 'migrate', '--force'], env: $environment, timeout: 120))->mustRun();

    $children = [
        // Laravel's router script expects to run inside public/.
        'web' => new Process(
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", '../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php'],
            'public', $environment, timeout: null,
        ),
        'sweeper' => new Process([PHP_BINARY, 'artisan', 'stock:sweep', '--watch'], env: $environment, timeout: null),
    ];
    foreach ($children as $name => $child) {
        $child->start(function (string $type, string $text): void {
            // The web server reports every request. Only show what is not routine.
            foreach (explode("\n", $text) as $line) {
                if (trim($line) !== '' && ! preg_match('/ (Accepted|Closing|\[2\d\d\]: .*|\[3\d\d\]: .*)$|Development Server|\[\w+\] URI: |^\s+\S+ .*~/', rtrim($line))) {
                    fwrite(STDERR, $line."\n");
                }
            }
        });
    }

    echo "StockGuard is running at http://127.0.0.1:{$port}\nPress Ctrl+C to stop.\n";
    while (! $stopping) {
        foreach ($children as $name => $child) {
            if (! $child->isRunning()) {
                throw new RuntimeException("The {$name} process stopped: ".$child->getErrorOutput());
            }
        }
        usleep(200_000);
    }
} finally {
    echo "Stopping...\n";
    array_map(fn (Process $child) => $child->stop(3), $children);
    $postgres?->stop();
}
