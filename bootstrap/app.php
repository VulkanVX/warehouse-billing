<?php

use App\Http\ApiErrors;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Http\Request;

// This JSON API only accepts the actual HTTP verb, with no HTML form overrides.
Request::setAllowedHttpMethodOverride([]);

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        apiPrefix: '',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Monetary input must be validated exactly as submitted.
        $middleware->remove([TrimStrings::class, ConvertEmptyStringsToNull::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // The API handler logs a correlation ID. Avoid a second log with SQL and request data.
        $exceptions->report(fn (Throwable $e) => app()->runningInConsole() && PHP_SAPI !== 'cli-server');
        $exceptions->render(fn (Throwable $e) => ApiErrors::render($e));
    })->create();
