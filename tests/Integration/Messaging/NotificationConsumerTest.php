<?php

namespace Tests\Integration\Messaging;

use App\Jobs\SendDocumentDeletedNotification;
use App\Mail\DocumentDeletedMail;
use App\Models\DocumentDeletionEvent;
use App\Models\NotificationDelivery;
use App\Queue\MessagingTopology;
use App\Services\Outbox\OutboxRelay;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Concerns\UsesRabbitMQ;
use Tests\TestCase;

/**
 * Outbox -> RabbitMQ -> Laravel's queue worker -> mail, on the real broker.
 * (The process-level behaviour of rabbitmq:consume is in ConsumerProcessTest.)
 */
class NotificationConsumerTest extends TestCase
{
    use RefreshDatabase;
    use UsesRabbitMQ;

    protected function setUp(): void
    {
        parent::setUp();

        config(['documents.notification_email' => 'ops@example.test']);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(string $reason = 'manual'): array
    {
        $id = strtolower((string) Str::ulid());

        return [
            'schema' => 'document.deleted.v1',
            'event_id' => $id,
            'document_id' => strtolower((string) Str::ulid()),
            'original_name' => 'report.pdf',
            'extension' => 'pdf',
            'size_bytes' => 10,
            'reason' => $reason,
            'uploaded_at' => '2026-12-11T10:00:00.000000Z',
            'deleted_at' => '2026-12-11T11:00:00.000000Z',
        ];
    }

    private function consumeOne(string $queue): void
    {
        // Same worker the consumer command uses; maxTries and backoff come from the job.
        app('queue.worker')->runNextJob('rabbitmq', $queue, new WorkerOptions(sleep: 0, maxTries: 0));
    }

    public function test_a_deletion_event_travels_from_the_outbox_to_an_email(): void
    {
        Mail::fake();
        $name = $this->uniqueQueue();
        $payload = $this->payload('expired');
        DocumentDeletionEvent::create(['id' => $payload['event_id'], 'document_id' => $payload['document_id'], 'payload' => $payload]);

        (new OutboxRelay(app('queue'), app(MessagingTopology::class), 'rabbitmq', $name))->run(100);
        $this->consumeOne($name);

        Mail::assertSent(DocumentDeletedMail::class, fn (DocumentDeletedMail $mail) => $mail->hasTo('ops@example.test')
            && $mail->payload == $payload); // == : MySQL JSON reorders the keys
        $this->assertDatabaseHas('notification_deliveries', ['event_id' => $payload['event_id']]);
        $this->assertSame(0, $this->broker()->size($name), 'the message was acknowledged');
    }

    public function test_the_same_event_delivered_twice_sends_one_email(): void
    {
        Mail::fake();
        $name = $this->declaredQueue();
        $payload = $this->payload();

        $this->broker()->push(new SendDocumentDeletedNotification($payload), '', $name);
        $this->broker()->push(new SendDocumentDeletedNotification($payload), '', $name);

        $this->consumeOne($name);
        $this->consumeOne($name);

        Mail::assertSentCount(1);
        $this->assertSame(1, NotificationDelivery::query()->count());
        $this->assertSame(0, $this->broker()->size($name), 'both deliveries were acknowledged');
    }

    public function test_a_failing_job_is_retried_then_dead_lettered_after_the_last_attempt(): void
    {
        // No recipient: every attempt fails.
        config(['documents.notification_email' => null]);
        $name = $this->declaredQueue();
        $payload = $this->payload();

        $job = new SendDocumentDeletedNotification($payload);
        $job->tries = 3;
        $job->backoff = [1, 1];
        $this->broker()->push($job, '', $name);

        $deadline = microtime(true) + 30;
        while ($this->broker()->size($name.'.failed') === 0 && microtime(true) < $deadline) {
            $this->consumeOne($name);
            usleep(200_000);
        }

        $this->assertSame(1, $this->broker()->size($name.'.failed'), 'dead-lettered after the last attempt');
        $this->assertSame(0, $this->broker()->size($name));

        $dead = $this->broker()->pop($name.'.failed');
        $this->assertSame($payload, unserialize($dead->payload()['data']['command'])->payload);
        $this->assertSame(3, $dead->attempts(), 'three attempts were made');
        $dead->delete();
    }

    public function test_a_payload_of_an_unknown_schema_goes_straight_to_the_dead_letter_queue(): void
    {
        $name = $this->declaredQueue();
        $this->broker()->push(new SendDocumentDeletedNotification(['schema' => 'document.deleted.v9', 'event_id' => 'x']), '', $name);

        $this->consumeOne($name);

        $this->assertSame(1, $this->broker()->size($name.'.failed'));
        $this->assertSame(0, $this->broker()->size($name));
    }
}
