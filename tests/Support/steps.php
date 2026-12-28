<?php

declare(strict_types=1);

/*
 * One competitor in a race: a process with its own database connection. It reads its steps as JSON from stdin
 * and prints one line of JSON for each result. It loads StockKeeper without the rest of Laravel, to stay small.
 */

use App\Stock\Receipt;
use App\Stock\Refusal;
use App\Stock\StockKeeper;
use Illuminate\Container\Container;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\ConfigurationUrlParser;
use Tests\Support\RandomShopper;

require __DIR__.'/../../vendor/autoload.php';

$config = require __DIR__.'/../../config/database.php';
$db = (new ConnectionFactory(new Container))->make((new ConfigurationUrlParser)->parseConfiguration($config['connections']['pgsql']), 'pgsql');
$keeper = new StockKeeper($db);
$job = json_decode((string) stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);

$report = function (array $result): void {
    echo json_encode($result, JSON_THROW_ON_ERROR), "\n";
};

// To be killed at an exact place, a worker can stop for good after its nth statement or after its commit.
$events = new Dispatcher;
$db->setEventDispatcher($events);
$pause = function () use ($report): never {
    $report(['outcome' => 'paused']);
    sleep(600);
    exit(1);
};
if (isset($job['pauseAfterWrite'])) {
    $writes = 0;
    $events->listen(QueryExecuted::class, function (QueryExecuted $query) use (&$writes, $job, $pause): void {
        if ($query->connection->transactionLevel() > 0 && ! str_starts_with($query->sql, 'SELECT') && ++$writes === $job['pauseAfterWrite']) {
            $pause();
        }
    });
}
if (getenv('TEST_PAUSES')) {
    // Stretches every race: a random pause while holding whatever locks the statement took.
    $events->listen(QueryExecuted::class, function (): void {
        if (random_int(1, 10) === 1) {
            usleep(random_int(0, 200_000));
        }
    });
}
if ($job['pauseAfterCommit'] ?? false) {
    $events->listen(TransactionCommitted::class, $pause);
}

$db->getPdo();
foreach ($job['steps'] as [$method, $arguments]) {
    try {
        if ($method === 'shopAtRandom') {
            $report(['outcome' => 'done'] + (new RandomShopper($db, $keeper))->run(...$arguments));

            continue;
        }
        $result = $keeper->{$method}(...$arguments);
        $report(match (true) {
            $result instanceof Receipt => ['outcome' => $result->replayed ? 'replayed' : 'done', 'id' => $result->reservationId],
            is_int($result) => ['outcome' => "ended {$result}"],
            default => ['outcome' => 'done'],
        });
    } catch (Refusal $e) {
        $report(['outcome' => $e->reason->value]);
    } catch (PDOException $e) {
        // Deadlocks and broken constraints show up here. No test accepts them.
        $report(['outcome' => 'SQLSTATE '.($e->errorInfo[0] ?? $e->getCode()), 'detail' => $e->getMessage()]);
    }
}
