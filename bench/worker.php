<?php

declare(strict_types=1);

/* One buyer process of the benchmark. Buys one unit at a time for a few seconds, and prints how long each took. */

use App\Stock\StockKeeper;
use Bench\Strategies;
use Illuminate\Container\Container;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Support\ConfigurationUrlParser;

require __DIR__.'/../vendor/autoload.php';

[, $what, $worker, $skus, $seconds] = $argv + ['', '', '0', '1', '5'];

$config = require __DIR__.'/../config/database.php';
$db = (new ConnectionFactory(new Container))->make((new ConfigurationUrlParser)->parseConfiguration($config['connections']['pgsql']), 'pgsql');
$keeper = new StockKeeper($db);
$strategies = new Strategies($db->getPdo());

$buy = match ($what) {
    'conditional' => $strategies->conditionalUpdate(...),
    'for-update' => $strategies->selectForUpdate(...),
    'optimistic' => $strategies->optimisticVersion(...),
    'service' => function (int $sku) use ($keeper, $worker): int {
        static $n = 0;
        $keeper->reserve([['sku' => "sku-{$sku}", 'quantity' => 1]], 600, "{$worker}-".$n++);

        return 1;
    },
    default => throw new InvalidArgumentException($what),
};

// The starting gun: run.php holds this lock until every process is waiting for it.
$db->select('SELECT pg_advisory_lock_shared(1), pg_advisory_unlock_shared(1)');

$times = [];
$attempts = 0;
$end = hrtime(true) + (int) $seconds * 1_000_000_000;
while (($start = hrtime(true)) < $end) {
    $attempts += $buy(mt_rand(1, (int) $skus));
    $times[] = intdiv(hrtime(true) - $start, 1000);
}
echo json_encode(['attempts' => $attempts, 'microseconds' => $times], JSON_THROW_ON_ERROR);
