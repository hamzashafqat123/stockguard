<?php

use App\Demo\Rush;
use App\Stock\StockKeeper;
use Illuminate\Support\Facades\Artisan;

Artisan::command('stock:sweep {--watch : Keep running, and look once a second}', function (StockKeeper $keeper): void {
    do {
        try {
            $expired = $keeper->expireOverdue();
        } catch (PDOException $e) {
            // The database may be restarting. Without --watch this is an error; with it, try again.
            $this->option('watch') || throw $e;
            report($e);
            $expired = 0;
        }
        if ($expired > 0) {
            $this->info("{$expired} expired");
        } elseif ($this->option('watch')) {
            sleep(1);
        }
    } while ($expired > 0 || $this->option('watch'));
})->purpose('Give back the stock of reservations whose time is up');

Artisan::command('demo:buyers {mode} {code} {first} {count}', function (Rush $rush, string $mode, string $code, string $first, string $count): void {
    $rush->buy($mode, $code, (int) $first, (int) $count);
})->purpose('One process of the demo page')->setHidden();
