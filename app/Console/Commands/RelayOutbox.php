<?php

namespace App\Console\Commands;

use App\Services\Outbox\OutboxRelay;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class RelayOutbox extends Command
{
    protected $signature = 'outbox:relay {--batch= : Events per run (default: OUTBOX_BATCH_SIZE)}';

    protected $description = 'Publish unpublished deletion events to RabbitMQ';

    public function handle(OutboxRelay $relay): int
    {
        $batch = $this->option('batch');
        $batch = $batch === null ? (int) config('documents.outbox_batch_size') : $batch;

        if (filter_var($batch, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            $this->error('--batch must be a positive integer.');

            return self::INVALID;
        }

        $result = $relay->run((int) $batch);

        // Quiet when idle: the schedule runs this every 10 seconds.
        if ($result->selected > 0) {
            Log::info('outbox.relay', ['batch' => (int) $batch] + $result->toArray());
        }

        $this->info(sprintf('selected=%d published=%d failed=%d', $result->selected, $result->published, $result->failed));

        return self::SUCCESS;
    }
}
