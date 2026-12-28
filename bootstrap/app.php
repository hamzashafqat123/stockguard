<?php

use App\Http\Problem;
use App\Stock\Refusal;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// No sessions or cookies anywhere, so the application needs no APP_KEY.
return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        then: fn () => Route::group([], __DIR__.'/../routes/demo.php'),
    )
    ->withMiddleware()
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontReport(Refusal::class);
        // Every error is an application/problem+json document (RFC 9457).
        $exceptions->render(fn (Throwable $e, Request $request) => Problem::from($e));
    })->create();
