<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Physical cleanup of expired documents. The 10 minute mutex expiry keeps a
// scheduler killed mid-run from blocking the next runs for the default 24 hours.
Schedule::command('documents:cleanup')
    ->everyMinute()
    ->withoutOverlapping(10)
    ->onOneServer();
