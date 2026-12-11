<?php

namespace App\Providers;

use App\Services\Documents\Validation\DocxInspector;
use Illuminate\Cache\RateLimiting\Limit;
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
    }
}
