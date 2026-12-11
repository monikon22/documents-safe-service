<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Physical cleanup of expired documents. The 10 minute mutex expiry keeps a
// scheduler killed mid-run from blocking the next runs for the default 24 hours.
// --quiet keeps the plain-text summary out of the container log; the run still
// writes its structured "documents.cleanup" log line, which appendOutputTo sends
// to the container's stdout instead of the scheduler's default /dev/null.
Schedule::command('documents:cleanup --quiet')
    ->everyMinute()
    ->withoutOverlapping(10)
    ->onOneServer()
    ->appendOutputTo('/proc/1/fd/1');
