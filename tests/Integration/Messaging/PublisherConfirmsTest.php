<?php

namespace Tests\Integration\Messaging;

use App\Jobs\SendDocumentDeletedNotification;
use App\Queue\PublishNotConfirmedException;
use PhpAmqpLib\Message\AMQPMessage;
use ReflectionMethod;
use Tests\Concerns\UsesRabbitMQ;
use Tests\TestCase;

/** Real RabbitMQ. */
class PublisherConfirmsTest extends TestCase
{
    use UsesRabbitMQ;

    public function test_publishes_a_persistent_message_after_the_broker_confirmed_it(): void
    {
        $name = $this->declaredQueue();
        $payload = ['schema' => 'document.deleted.v1', 'event_id' => 'evt', 'document_id' => 'doc'];

        $this->broker()->push(new SendDocumentDeletedNotification($payload), '', $name);

        // push() returned, so the confirm has arrived: the message is in the queue.
        $this->assertSame(1, $this->broker()->size($name));

        $job = $this->broker()->pop($name);
        $this->assertNotNull($job);
        $this->assertSame(AMQPMessage::DELIVERY_MODE_PERSISTENT, $job->getRabbitMQMessage()->get('delivery_mode'));
        $this->assertSame($payload, unserialize($job->payload()['data']['command'])->payload);
        $job->delete();
    }

    public function test_an_unroutable_message_is_reported_instead_of_being_lost(): void
    {
        $broker = $this->broker();
        $publish = new ReflectionMethod($broker, 'publishBasic');

        try {
            // Default exchange, routing key without a queue behind it.
            $publish->invoke($broker, new AMQPMessage('{}'), '', $this->uniqueQueue());
            $this->fail('An unroutable message must raise.');
        } catch (PublishNotConfirmedException $e) {
            $this->assertStringContainsString('312 NO_ROUTE', $e->getMessage());
        }

        // The channel is still usable afterwards.
        $name = $this->declaredQueue();
        $broker->push(new SendDocumentDeletedNotification(['event_id' => 'evt']), '', $name);
        $this->assertSame(1, $broker->size($name));
    }

    public function test_delayed_retries_are_published_with_confirms_and_come_back(): void
    {
        $name = $this->declaredQueue();

        $this->broker()->laterRaw(1, json_encode(['id' => 'x', 'job' => 'noop', 'data' => []]), $name, 1);

        $deadline = microtime(true) + 10;
        while ($this->broker()->size($name) === 0 && microtime(true) < $deadline) {
            usleep(200_000);
        }

        $this->assertSame(1, $this->broker()->size($name));
    }
}
