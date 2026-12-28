<?php

use App\Http\Controllers\AuditController;
use App\Http\Controllers\ReservationController;
use App\Http\Controllers\SkuController;
use Illuminate\Support\Facades\Route;

Route::pattern('code', '[A-Za-z0-9._-]{1,64}');
Route::pattern('id', '[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}');

Route::get('skus', [SkuController::class, 'index']);
Route::post('skus', [SkuController::class, 'store']);
Route::get('skus/{code}', [SkuController::class, 'show']);
Route::post('skus/{code}/adjustments', [SkuController::class, 'adjust']);

Route::post('reservations', [ReservationController::class, 'store']);
Route::get('reservations/{id}', [ReservationController::class, 'show']);
Route::post('reservations/{id}/confirm', [ReservationController::class, 'confirm']);
Route::post('reservations/{id}/release', [ReservationController::class, 'release']);

Route::get('audit', AuditController::class);
