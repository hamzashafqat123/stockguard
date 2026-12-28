<?php

use App\Demo\DemoController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

Route::get('/', [DemoController::class, 'page']);
Route::post('demo/{mode}/rush', [DemoController::class, 'rush'])->whereIn('mode', ['guarded', 'unsafe']);
Route::get('demo/{mode}/{code}', [DemoController::class, 'state'])->whereIn('mode', ['guarded', 'unsafe']);

Route::get('health', function () {
    DB::select('SELECT 1 FROM skus LIMIT 1');

    return ['status' => 'ok'];
});
