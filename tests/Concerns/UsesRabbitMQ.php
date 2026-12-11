<?php

namespace Tests\Concerns;

use App\Queue\ConfirmingRabbitMQQueue;
use App\Queue\MessagingTopology;
use Illuminate\Support\Facades\ParallelTesting;
use Illuminate\Support\Str;
use Throwable;

/**
 * Real RabbitMQ in a test. The staging stack's consumer reads "notifications",
 * and parallel test processes share the broker, so every test works on queues
 * with a unique name (parallel token plus random part) and removes them after.
 */
trait UsesRabbitMQ
{
    /** @var list<string> */
    private array $testQueues = [];

    protected function uniqueQueue(): string
    {
        $token = ParallelTesting::token() ?: '0';
        $name = 'test.'.$token.'.'.Str::lower(Str::random(12));

        // Registered before anything is declared, so a failing test cleans up too.
        // beforeApplicationDestroyed: the queue manager is gone after tearDown().
        if ($this->testQueues === []) {
            $this->beforeApplicationDestroyed(fn () => $this->deleteTestQueues());
        }

        $this->testQueues[] = $name;

        return $name;
    }

    /**
     * A test queue with the production topology (main queue with dead-letter
     * routing plus its ".failed" queue).
     */
    protected function declaredQueue(string $connection = 'rabbitmq'): string
    {
        $name = $this->uniqueQueue();
        app(MessagingTopology::class)->ensure($connection, $name);

        return $name;
    }

    protected function broker(string $connection = 'rabbitmq'): ConfirmingRabbitMQQueue
    {
        $queue = app('queue')->connection($connection);
        $this->assertInstanceOf(ConfirmingRabbitMQQueue::class, $queue);

        return $queue;
    }

    protected function deleteTestQueues(): void
    {
        if ($this->testQueues === []) {
            return;
        }

        try {
            $broker = $this->broker();

            foreach ($this->testQueues as $name) {
                // Retry delay queues expire by themselves (x-expires); the
                // one-second queue is dropped here to leave nothing behind.
                foreach ([$name, $name.'.failed', $name.'.delay.1000'] as $queue) {
                    $broker->deleteQueue($queue);
                }
            }
        } catch (Throwable) {
            // Cleanup must not hide the result of the test.
        }

        $this->testQueues = [];
    }
}
