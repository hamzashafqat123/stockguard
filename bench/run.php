<?php

declare(strict_types=1);

/*
 * Measures reservations per second against a real PostgreSQL. Takes about six minutes.
 *
 *   php bench/run.php
 */

use App\Stock\StockKeeper;
use App\Stock\StockReader;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Local\LocalPostgres;
use Symfony\Component\Process\Process;

chdir(dirname(__DIR__));
require 'vendor/autoload.php';

const SECONDS = 5;
const ROUNDS = 3;
const SKUS = 100;

$postgres = getenv('DB_URL') ? null : LocalPostgres::start('bench');
$schema = 'bench_'.bin2hex(random_bytes(4));
$environment = ['DB_SCHEMA' => $schema, 'DB_LOCK_TIMEOUT' => '60s'] + ($postgres ? ['DB_URL' => $postgres->url] : []);
foreach ($environment as $name => $value) {
    putenv("{$name}={$value}");
    $_ENV[$name] = $_SERVER[$name] = $value;
}
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$db = DB::connection();

/** @return array{perSecond: float, p50: float, p99: float, attempts: float} */
function measure(ConnectionInterface $db, string $what, int $processes, int $skus): array
{
    $db->select('SELECT pg_advisory_lock(1)');
    $workers = [];
    for ($i = 0; $i < $processes; $i++) {
        $workers[] = $worker = new Process([PHP_BINARY, 'bench/worker.php', $what, uniqid("{$i}-"), (string) $skus, (string) SECONDS], timeout: 120);
        $worker->start();
    }
    do {
        usleep(20_000);
        foreach ($workers as $worker) {
            $worker->isRunning() || throw new RuntimeException($worker->getErrorOutput().$worker->getOutput());
        }
        $waiting = $db->scalar("SELECT count(*) FROM pg_locks WHERE locktype = 'advisory' AND NOT granted");
    } while ($waiting < $processes);
    $db->select('SELECT pg_advisory_unlock(1)');

    $times = [];
    $attempts = 0;
    foreach ($workers as $worker) {
        $worker->wait() === 0 || throw new RuntimeException($worker->getErrorOutput().$worker->getOutput());
        $result = json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        $attempts += $result['attempts'];
        array_push($times, ...$result['microseconds']);
    }
    sort($times);

    return [
        'perSecond' => count($times) / SECONDS,
        'p50' => $times[intdiv(count($times), 2)] / 1000,
        'p99' => $times[(int) (count($times) * 0.99)] / 1000,
        'attempts' => $attempts / count($times),
    ];
}

/** @param  non-empty-list<array{perSecond: float, p50: float, p99: float, attempts: float}>  $rounds */
function printRow(string $label, int $processes, array $rounds): void
{
    usort($rounds, fn (array $a, array $b): int => $a['perSecond'] <=> $b['perSecond']);
    $median = $rounds[intdiv(count($rounds), 2)];
    printf("| %-22s | %2d | %5.0f | %4.0f to %4.0f | %6.1f ms | %6.1f ms | %5.2f |\n", $label, $processes,
        $median['perSecond'], $rounds[0]['perSecond'], $rounds[count($rounds) - 1]['perSecond'], $median['p50'], $median['p99'], $median['attempts']);
}

try {
    $db->statement("CREATE SCHEMA {$schema}");
    Artisan::call('migrate', ['--force' => true]);
    $db->unprepared('CREATE TABLE bench_stock (id bigint PRIMARY KEY, on_hand bigint NOT NULL, reserved bigint NOT NULL, version bigint NOT NULL);
        CREATE TABLE bench_movements (id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY, sku_id bigint NOT NULL, reserved_change bigint NOT NULL);
        INSERT INTO bench_stock VALUES (1, 100000000, 0, 0)');
    $db->insert("INSERT INTO skus (code, name) SELECT 'sku-' || n, 'Bench' FROM generate_series(1, ?) n", [SKUS]);
    $keeper = app(StockKeeper::class);
    foreach (range(1, SKUS) as $n) {
        $keeper->adjust("sku-{$n}", 1_000_000, 'restocked', "opening-{$n}");
    }

    echo $db->scalar('SELECT version()'), "\n", ROUNDS, ' rounds of ', SECONDS, " s each, in turn. The median round is shown, with the slowest and fastest.\n\n";
    echo "| What                   | Processes | Per second | Range | p50 | p99 | Attempts |\n|---|---|---|---|---|---|---|\n";

    foreach ([1, 4, 12] as $processes) {
        $results = [];
        for ($round = 0; $round < ROUNDS; $round++) {
            foreach (['conditional', 'for-update', 'optimistic'] as $strategy) {
                $results[$strategy][] = measure($db, $strategy, $processes, 1);
            }
        }
        foreach ($results as $strategy => $rounds) {
            printRow($strategy.', one SKU', $processes, $rounds);
        }
    }
    foreach ([1 => [1, 4, 12], SKUS => [4, 12]] as $skus => $levels) {
        foreach ($levels as $processes) {
            $rounds = [];
            for ($round = 0; $round < ROUNDS; $round++) {
                $rounds[] = measure($db, 'service', $processes, $skus);
            }
            printRow("StockGuard, {$skus} SKU".($skus > 1 ? 's' : ''), $processes, $rounds);
        }
    }

    $written = $db->selectOne('SELECT (SELECT reserved FROM bench_stock) AS counter, (SELECT count(*) FROM bench_movements) AS ledger');
    $exact = $written->counter === $written->ledger && app(StockReader::class)->audit()['balanced'];
    echo "\nCounters and ledgers afterwards: ", $exact ? "equal\n" : "DIFFERENT\n";
} finally {
    $db->statement("DROP SCHEMA {$schema} CASCADE");
    $db->disconnect();
    $postgres?->stop();
}
exit($exact ? 0 : 1);
