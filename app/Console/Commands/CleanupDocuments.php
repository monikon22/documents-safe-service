<?php

namespace App\Console\Commands;

use App\Services\Documents\DocumentCleanupService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class CleanupDocuments extends Command
{
    protected $signature = 'documents:cleanup
        {--batch= : Documents per batch (default: CLEANUP_BATCH_SIZE)}
        {--budget= : Seconds to keep claiming batches, 0 for one batch (default: CLEANUP_TIME_BUDGET_SECONDS)}';

    protected $description = 'Delete expired documents and retry unfinished file removals';

    public function handle(DocumentCleanupService $cleanup): int
    {
        $batch = $this->option('batch');
        $batch = $batch === null ? (int) config('documents.cleanup_batch_size') : $batch;

        if (filter_var($batch, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            $this->error('--batch must be a positive integer.');

            return self::INVALID;
        }

        $budget = $this->option('budget');
        $budget = $budget === null ? (int) config('documents.cleanup_time_budget_seconds') : $budget;

        if (filter_var($budget, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) === false) {
            $this->error('--budget must be a non-negative integer.');

            return self::INVALID;
        }

        $result = $cleanup->run((int) $batch, (int) $budget);

        Log::info('documents.cleanup', ['batch' => (int) $batch, 'budget' => (int) $budget] + $result->toArray());

        $this->info(sprintf(
            'claimed=%d lost=%d reconciled=%d failed=%d',
            $result->claimed,
            $result->lost,
            $result->reconciled,
            $result->failed,
        ));

        return self::SUCCESS;
    }
}
