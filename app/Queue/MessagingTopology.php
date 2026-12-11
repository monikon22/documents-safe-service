<?php

namespace App\Queue;

use Illuminate\Queue\QueueManager;
use Illuminate\Support\Facades\Log;
use PhpAmqpLib\Exception\AMQPProtocolChannelException;
use RuntimeException;

/**
 * The single place that declares the RabbitMQ topology.
 *
 *   notifications         durable classic queue; dead-letters rejected
 *                         (permanently failed) messages to the default
 *                         exchange with routing key "notifications.failed"
 *   notifications.failed  durable classic queue, the dead-letter queue
 *
 * The arguments of the main queue come from ConfirmingRabbitMQQueue (the same
 * method the library uses when it declares the queue on first publish), so a
 * declaration by this class and one by the library are always equivalent.
 * Delay queues for retries ("notifications.delay.<ms>") are created by the
 * library on demand and expire by themselves.
 *
 * Why classic and not quorum: there is a single broker node, so replication
 * would add nothing, and the library's retry design (delay queues with TTL and
 * dead-lettering back into the main queue) is built for classic queues.
 * Quorum queues dead-letter at-most-once unless "x-dead-letter-strategy" is
 * set to at-least-once, which also requires overflow reject-publish. The
 * messages are persistent and the queues durable, so they survive a broker
 * restart; publisher confirms cover the hand-over to the broker.
 *
 * Declaring is idempotent: an identical redeclaration is a no-op.
 */
class MessagingTopology
{
    public function __construct(private readonly QueueManager $queues) {}

    /**
     * @return list<string> names of the queues that exist afterwards
     *
     * @throws RuntimeException when an existing queue has incompatible arguments
     */
    public function ensure(string $connection = 'rabbitmq', ?string $queueName = null): array
    {
        $queue = $this->queues->connection($connection);

        if (! $queue instanceof ConfirmingRabbitMQQueue) {
            throw new RuntimeException(sprintf('Queue connection "%s" is not a RabbitMQ connection with publisher confirms.', $connection));
        }

        $name = $queueName ?? $queue->getQueue();
        $declared = [];

        // The dead-letter queue goes first: the main queue routes into it.
        $deadLetter = $queue->deadLetterQueue($name);
        if ($deadLetter !== null) {
            $this->declare($queue, $deadLetter, []);
            $declared[] = $deadLetter;
        }

        $this->declare($queue, $name, $queue->queueArguments($name));
        $declared[] = $name;

        return $declared;
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function declare(ConfirmingRabbitMQQueue $queue, string $name, array $arguments): void
    {
        try {
            $queue->declareDurableQueue($name, $arguments);
        } catch (AMQPProtocolChannelException $e) {
            if ($e->amqp_reply_code !== 406) {
                throw $e;
            }

            Log::error('messaging.topology_conflict', ['queue' => $name, 'exception' => $e]);

            throw new RuntimeException(sprintf(
                'Queue "%s" already exists with different arguments (%s). It was probably declared by an older version. '
                .'Delete it once (an empty queue is safe to drop: rabbitmqctl delete_queue %s) and run messaging:setup again.',
                $name,
                $e->getMessage(),
                $name,
            ), 0, $e);
        }
    }
}
