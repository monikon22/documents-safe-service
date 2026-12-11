<?php

namespace App\Jobs;

use App\Mail\DocumentDeletedMail;
use App\Models\NotificationDelivery;
use App\Services\Documents\DeletionEventPayload;
use App\Support\Timestamp;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Emails the "document deleted" notification for one outbox event.
 *
 * Delivery guarantee: at least once. The message is acknowledged only after
 * the job returns, and the dedupe record is written after the mail was handed
 * to the mail server. A crash between those two steps (or a worker killed
 * while sending) redelivers the message and sends the email a second time.
 * Duplicates are therefore possible, but only after such a failure; a plain
 * redelivery of an already recorded event is skipped.
 *
 * A job that exceeds $timeout (SIGALRM in the worker) fails at once because of
 * $failOnTimeout: the message is dead-lettered and the worker process exits
 * (the container restarts it). $timeout (45 s) is above the SMTP timeout
 * (20 s) and below the 60 s after which the broker drops a connection that
 * missed two heartbeats.
 *
 * Retries: 5 attempts, delayed by the library's TTL delay queues (10, 30, 60,
 * 120 seconds). After the last attempt the message goes to the dead-letter
 * queue "notifications.failed" and a row is written to failed_jobs.
 */
class SendDocumentDeletedNotification implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 5;

    /** @var list<int> seconds before attempt 2, 3, 4 and 5 */
    public array $backoff = [10, 30, 60, 120];

    /** Seconds; below the worker timeout (60) and half the heartbeat window. */
    public int $timeout = 45;

    public bool $failOnTimeout = true;

    /**
     * @param  array<string, mixed>  $payload  event payload "document.deleted.v1"
     */
    public function __construct(public readonly array $payload) {}

    public function handle(): void
    {
        $eventId = $this->eventId();

        if (($this->payload['schema'] ?? null) !== DeletionEventPayload::SCHEMA || $eventId === '') {
            // Retrying cannot repair a malformed event: dead-letter it at once.
            $this->fail(new InvalidNotificationException('Unsupported event payload.'));

            return;
        }

        if (NotificationDelivery::query()->whereKey($eventId)->exists()) {
            Log::info('notifications.duplicate_skipped', $this->context());

            return;
        }

        Mail::to($this->recipient())->send(new DocumentDeletedMail($this->payload));

        $now = Timestamp::db(now());
        NotificationDelivery::query()->insertOrIgnore([
            'event_id' => $eventId,
            'delivered_at' => $now,
            'created_at' => $now,
        ]);

        Log::info('notifications.delivered', $this->context() + ['attempt' => $this->attempts()]);
    }

    public function failed(Throwable $exception): void
    {
        Log::error('notifications.failed', $this->context() + ['exception' => $exception]);
    }

    private function recipient(): string
    {
        $address = config('documents.notification_email');

        if (! is_string($address) || filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidNotificationException('NOTIFICATION_EMAIL is missing or is not a valid email address.');
        }

        return $address;
    }

    private function eventId(): string
    {
        return (string) ($this->payload['event_id'] ?? '');
    }

    /**
     * @return array<string, mixed>
     */
    private function context(): array
    {
        return [
            'event_id' => $this->eventId(),
            'document_id' => $this->payload['document_id'] ?? null,
            'reason' => $this->payload['reason'] ?? null,
        ];
    }
}
