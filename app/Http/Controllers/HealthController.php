<?php

namespace App\Http\Controllers;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Readiness probe: can this instance serve requests right now?
 *
 * RabbitMQ is deliberately not checked. The HTTP request path never talks to
 * the broker (deletions go through the outbox), so a broker outage must not
 * take the web tier out of rotation. The output stays free of error details;
 * the cause is logged.
 */
class HealthController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $checks = [
            'database' => $this->probe('database', fn () => DB::select('select 1')),
            'redis' => $this->probe('redis', fn () => Redis::connection()->ping()),
            'storage' => $this->probe('storage', $this->storageIsWritable(...)),
        ];

        $healthy = ! in_array('fail', $checks, true);

        return response()
            ->json(['status' => $healthy ? 'ok' : 'unavailable', 'checks' => $checks], $healthy ? 200 : 503)
            ->header('Cache-Control', 'no-store');
    }

    /**
     * @param  Closure(): mixed  $check
     */
    private function probe(string $name, Closure $check): string
    {
        try {
            $check();

            return 'ok';
        } catch (Throwable $e) {
            Log::error('Health check failed.', ['check' => $name, 'exception' => $e]);

            return 'fail';
        }
    }

    private function storageIsWritable(): void
    {
        $root = Storage::disk(config('documents.disk'))->path('');

        if (! is_dir($root) || ! is_writable($root)) {
            throw new RuntimeException("Documents storage [$root] is not a writable directory.");
        }
    }
}
