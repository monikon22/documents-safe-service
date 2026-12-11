<?php

namespace Tests\Integration\Messaging;

use App\Jobs\SendDocumentDeletedNotification;
use App\Models\DocumentDeletionEvent;
use App\Queue\MessagingTopology;
use App\Services\Outbox\OutboxRelay;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\UsesRabbitMQ;
use Tests\TestCase;

/** Real RabbitMQ and MySQL. */
class OutboxRelayBrokerTest extends TestCase
{
    use RefreshDatabase;
    use UsesRabbitMQ;

    private function outboxRow(): DocumentDeletionEvent
    {
        $id = strtolower((string) Str::ulid());

        return DocumentDeletionEvent::create([
            'id' => $id,
            'document_id' => strtolower((string) Str::ulid()),
            'payload' => [
                'schema' => 'document.deleted.v1',
                'event_id' => $id,
                'document_id' => 'doc',
                'original_name' => 'a.pdf',
                'reason' => 'manual',
            ],
        ])->fresh();
    }

    private function relay(string $queue, string $connection = 'rabbitmq'): OutboxRelay
    {
        return new OutboxRelay(app('queue'), app(MessagingTopology::class), $connection, $queue);
    }

    public function test_publishes_due_rows_with_confirms_and_marks_them_published(): void
    {
        $name = $this->uniqueQueue();
        $row = $this->outboxRow();

        // The relay declares the topology itself before the first publish.
        $result = $this->relay($name)->run(100);

        $this->assertSame(1, $result->published);
        $this->assertNotNull($row->fresh()->published_at);
        $this->assertSame(1, $this->broker()->size($name));

        $job = $this->broker()->pop($name);
        $this->assertSame($row->payload, unserialize($job->payload()['data']['command'])->payload);
        $this->assertSame(SendDocumentDeletedNotification::class, $job->payload()['data']['commandName']);
        $job->delete();

        // Published rows are not published again.
        $this->assertSame(0, $this->relay($name)->run(100)->selected);
    }

    public function test_a_broker_outage_keeps_the_row_and_the_next_run_after_recovery_publishes_it(): void
    {
        $name = $this->declaredQueue();
        $row = $this->outboxRow();

        // Nothing listens on port 1: the connection is refused at once.
        config(['queue.connections.rabbitmq_down' => array_replace_recursive(config('queue.connections.rabbitmq'), [
            'hosts' => [['port' => 1]],
            'options' => ['connection_timeout' => 1.0],
        ])]);

        $started = microtime(true);
        $result = $this->relay($name, 'rabbitmq_down')->run(100);

        $this->assertLessThan(5, microtime(true) - $started, 'the relay must fail fast');
        $this->assertSame(1, $result->failed);

        $row = $row->fresh();
        $this->assertNull($row->published_at);
        $this->assertSame(1, $row->attempts);
        $this->assertNotNull($row->next_attempt_at);
        $this->assertNotEmpty($row->last_error);
        $this->assertSame(0, $this->broker()->size($name));

        // Still in backoff.
        $this->assertSame(0, $this->relay($name)->run(100)->selected);

        $this->travel(10)->seconds();
        $this->assertSame(1, $this->relay($name)->run(100)->published);
        $this->assertNotNull($row->fresh()->published_at);
        $this->assertSame(1, $this->broker()->size($name));
    }
}
