<?php

namespace Tests\Integration\Messaging;

use App\Jobs\SendDocumentDeletedNotification;
use App\Queue\MessagingTopology;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\Concerns\UsesRabbitMQ;
use Tests\TestCase;

/** Real RabbitMQ. */
class MessagingTopologyTest extends TestCase
{
    use UsesRabbitMQ;

    /**
     * @return array<string, mixed> queue definition from the management API
     */
    private function definition(string $queue): array
    {
        $host = config('queue.connections.rabbitmq.hosts.0');
        $url = sprintf('http://%s:15672/api/queues/%s/%s', $host['host'], rawurlencode($host['vhost']), rawurlencode($queue));

        for ($try = 0; $try < 10; $try++) {
            $response = Http::withBasicAuth($host['user'], $host['password'])->get($url);

            if ($response->successful()) {
                return $response->json();
            }

            usleep(300_000);
        }

        $this->fail("The management API does not know queue $queue.");
    }

    private function payload(): array
    {
        return ['schema' => 'document.deleted.v1', 'event_id' => 'evt', 'document_id' => 'doc'];
    }

    public function test_declares_a_durable_main_queue_with_dead_letter_routing_and_a_durable_dead_letter_queue(): void
    {
        $name = $this->uniqueQueue();

        $declared = app(MessagingTopology::class)->ensure('rabbitmq', $name);

        $this->assertSame([$name.'.failed', $name], $declared);

        $main = $this->definition($name);
        $this->assertTrue($main['durable']);
        $this->assertFalse($main['auto_delete']);
        $this->assertSame('classic', $main['arguments']['x-queue-type']);
        $this->assertSame('', $main['arguments']['x-dead-letter-exchange']);
        $this->assertSame($name.'.failed', $main['arguments']['x-dead-letter-routing-key']);

        $failed = $this->definition($name.'.failed');
        $this->assertTrue($failed['durable']);
        $this->assertSame('classic', $failed['arguments']['x-queue-type']);
        $this->assertArrayNotHasKey('x-dead-letter-exchange', $failed['arguments']);
    }

    public function test_declaring_twice_is_idempotent(): void
    {
        $name = $this->uniqueQueue();
        $topology = app(MessagingTopology::class);

        $topology->ensure('rabbitmq', $name);
        $topology->ensure('rabbitmq', $name);

        $this->assertTrue($this->broker()->isQueueExists($name));
    }

    public function test_the_setup_command_declares_the_default_queue_of_the_connection(): void
    {
        $name = $this->uniqueQueue();
        config(['queue.connections.rabbitmq.queue' => $name]);

        $this->artisan('messaging:setup')->expectsOutput("Declared: {$name}.failed, {$name}")->assertSuccessful();
        $this->artisan('messaging:setup')->assertSuccessful();

        $this->assertSame($name.'.failed', $this->definition($name)['arguments']['x-dead-letter-routing-key']);
    }

    public function test_the_library_declaring_the_queue_itself_does_not_conflict_with_the_topology(): void
    {
        $name = $this->uniqueQueue();

        // The queue does not exist: the library declares it on the first publish.
        $this->broker()->push(new SendDocumentDeletedNotification($this->payload()), '', $name);
        $this->assertSame($name.'.failed', $this->definition($name)['arguments']['x-dead-letter-routing-key']);

        app(MessagingTopology::class)->ensure('rabbitmq', $name);
        $this->assertSame(1, $this->broker()->size($name));
    }

    public function test_publishing_after_the_topology_exists_does_not_conflict_either(): void
    {
        $name = $this->declaredQueue();

        $this->broker()->push(new SendDocumentDeletedNotification($this->payload()), '', $name);
        // A retry goes through a delay queue that dead-letters back into the main queue.
        $this->broker()->laterRaw(1, json_encode(['id' => 'x', 'job' => 'noop']), $name);

        $this->assertSame(1, $this->broker()->size($name));
    }

    public function test_an_existing_queue_with_other_arguments_fails_with_an_actionable_message(): void
    {
        $name = $this->uniqueQueue();
        // What Stage 02's rabbitmq:queue-declare created: no dead-letter arguments.
        $this->broker()->declareDurableQueue($name, []);

        try {
            app(MessagingTopology::class)->ensure('rabbitmq', $name);
            $this->fail('An incompatible queue must not be accepted silently.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString("Queue \"$name\" already exists with different arguments", $e->getMessage());
            $this->assertStringContainsString("rabbitmqctl delete_queue $name", $e->getMessage());
        }
    }
}
