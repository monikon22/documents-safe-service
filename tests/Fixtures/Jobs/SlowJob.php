<?php

namespace Tests\Fixtures\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Takes a while and leaves marker files, so a test can signal a running
 * consumer and then see whether the job was finished.
 */
class SlowJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public readonly string $directory, public readonly int $seconds) {}

    public function handle(): void
    {
        touch($this->directory.'/started');
        // Not sleep(): a signal would cut it short and the job would look quicker than it is.
        $end = microtime(true) + $this->seconds;
        while (microtime(true) < $end) {
            usleep(100_000);
        }

        touch($this->directory.'/finished');
    }
}
