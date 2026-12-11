<?php

namespace App\Providers;

use App\Queue\RabbitMQConsumer;
use App\Services\Documents\Validation\DocxInspector;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(DocxInspector::class, fn (): DocxInspector => new DocxInspector(
            maxEntries: (int) config('documents.docx_max_entries'),
            maxUncompressedBytes: (int) config('documents.docx_max_uncompressed_bytes'),
        ));

        // The library's own consumer does not work with this Laravel version
        // (see RabbitMQConsumer). Package providers register before this one,
        // so this binding replaces theirs; rabbitmq:consume resolves it lazily.
        $this->app->singleton('rabbitmq.consumer', fn ($app): RabbitMQConsumer => new RabbitMQConsumer(
            $app['queue'],
            $app['events'],
            $app[ExceptionHandler::class],
            fn (): bool => $app->isDownForMaintenance(),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Per client IP, counted in the default cache store (Redis).
        RateLimiter::for('uploads', fn (Request $request): Limit => Limit::perMinute(
            (int) config('documents.upload_rate_limit_per_minute'),
        )->by((string) $request->ip()));

        RateLimiter::for('deletions', fn (Request $request): Limit => Limit::perMinute(
            (int) config('documents.delete_rate_limit_per_minute'),
        )->by((string) $request->ip()));
    }
}
