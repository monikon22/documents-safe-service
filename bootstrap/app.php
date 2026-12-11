<?php

use App\Http\Controllers\HealthController;
use App\Services\Documents\DocumentStorageException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            // Readiness probe. Registered outside the web group on purpose:
            // no session, cookies or CSRF, so a Redis outage shows up as a
            // 503 here instead of an error from the session middleware.
            Route::get('/health', HealthController::class)->name('health');

            // Staging/test helpers: never registered in production, whatever
            // the flag says. Outside the web group on purpose (see the file).
            if (config('documents.testing_endpoints') && ! app()->environment('production')) {
                Route::group([], base_path('routes/testing.php'));
            }
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // This callback runs before the configuration is loaded, so the
        // proxy list is applied once the application has booted.
        app()->booted(fn () => $middleware->trustProxies(
            at: config('app.trusted_proxies'),
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO,
        ));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // The cause (it may contain storage paths) goes to the log only.
        $exceptions->render(fn (DocumentStorageException $e) => response()->json([
            'message' => 'The document could not be stored. Please try again later.',
        ], 503));
    })->create();
