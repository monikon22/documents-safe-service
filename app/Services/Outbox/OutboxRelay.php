<?php

namespace App\Services\Outbox;

use App\Jobs\SendDocumentDeletedNotification;
use App\Models\DocumentDeletionEvent;
use App\Queue\MessagingTopology;
use App\Support\Timestamp;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Queue\QueueManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Moves unpublished deletion events from the outbox table to RabbitMQ.
 *
 * Delivery guarantee: at least once. A row gets published_at only after the
 * broker confirmed the message (publisher confirm, see ConfirmingRabbitMQQueue).
 * If the process dies, or the commit fails, after the confirm but before
 * published_at is stored, the row is published again and the consumer sees the
 * same event_id twice; it deduplicates on that id (SendDocumentDeletedNotification).
 * A row is never dropped: a failed attempt only increases attempts and moves
 * next_attempt_at into the future (OutboxBackoff).
 *
 * One batch runs in one transaction. The due rows are locked with
 * FOR UPDATE SKIP LOCKED, so concurrent relays take different rows. The
 * first failed publish ends the batch: a broker outage then costs one
 * connect/confirm timeout instead of one per row while rows stay locked, and
 * only the row that failed is penalised; the others are due again at the next
 * run. The HTTP request path never uses this class or the broker.
 */
class OutboxRelay
{
    public function __construct(
        private readonly QueueManager $queues,
        private readonly MessagingTopology $topology,
        private readonly string $connection = 'rabbitmq',
        private readonly ?string $queue = null,
    ) {}

    public function run(int $batch): OutboxRelayResult
    {
        return DB::transaction(function () use ($batch): OutboxRelayResult {
            $now = now();

            // The broker is not touched when nothing is due.
            $rows = DocumentDeletionEvent::query()
                ->whereNull('published_at')
                ->where(fn (Builder $due) => $due
                    ->whereNull('next_attempt_at')
                    ->orWhere('next_attempt_at', '<=', Timestamp::db($now)))
                ->orderBy('id')
                ->limit($batch)
                ->lock('for update skip locked')
                ->get();

            $published = 0;
            $failed = 0;
            $topologyReady = false;

            foreach ($rows as $row) {
                try {
                    $queueName = $this->queue ?? (string) config('queue.connections.'.$this->connection.'.queue');

                    if (! $topologyReady) {
                        $this->topology->ensure($this->connection, $queueName);
                        $topologyReady = true;
                    }

                    $this->queues->connection($this->connection)
                        ->push(new SendDocumentDeletedNotification($row->payload), '', $queueName);
                } catch (Throwable $e) {
                    $this->recordFailure($row, $e, $now);
                    $failed++;

                    break;
                }

                $row->forceFill(['published_at' => $now, 'next_attempt_at' => null])->save();
                $published++;
            }

            return new OutboxRelayResult($rows->count(), $published, $failed);
        });
    }

    private function recordFailure(DocumentDeletionEvent $row, Throwable $e, CarbonInterface $now): void
    {
        $attempts = $row->attempts + 1;
        $retryAt = $now->copy()->addSeconds(OutboxBackoff::seconds($attempts));

        $row->forceFill([
            'attempts' => $attempts,
            'next_attempt_at' => $retryAt,
            'last_error' => Str::limit($e::class.': '.$e->getMessage(), 1000, '...'),
        ])->save();

        Log::error('outbox.publish_failed', [
            'event_id' => $row->id,
            'document_id' => $row->document_id,
            'attempts' => $attempts,
            'next_attempt_at' => Timestamp::iso($retryAt),
            'exception' => $e,
        ]);
    }
}
