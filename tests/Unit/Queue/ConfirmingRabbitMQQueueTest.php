<?php

namespace Tests\Unit\Queue;

use App\Queue\ConfirmingRabbitMQQueue;
use App\Queue\PublishNotConfirmedException;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use PhpAmqpLib\Message\AMQPMessage;
use Tests\TestCase;
use VladimirYuldashev\LaravelQueueRabbitMQ\Queue\QueueConfig;

/**
 * The AMQP channel is mocked: the broker's confirm, nack and return frames are
 * replayed by calling the handlers the queue registered.
 */
class ConfirmingRabbitMQQueueTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    /** @var array<int, array{nack?: callable, returned?: callable}> */
    private array $handlers = [];

    private function queue(array $channels, float $timeout = 5.0, bool $reroute = false): ChannelStubQueue
    {
        $config = (new QueueConfig)->setQueue('notifications')->setOptions(['confirm_timeout' => $timeout]);

        if ($reroute) {
            $config->setRerouteFailed(true);
        }

        $queue = new ChannelStubQueue($config);
        $queue->channels = $channels;

        return $queue;
    }

    /** @return MockInterface&AMQPChannel */
    private function channel(): MockInterface
    {
        $channel = Mockery::mock(AMQPChannel::class);
        $channel->shouldReceive('confirm_select')->once();
        $channel->shouldReceive('set_nack_handler')->once()->andReturnUsing(function (callable $handler) use ($channel): void {
            $this->handlers[spl_object_id($channel)]['nack'] = $handler;
        });
        $channel->shouldReceive('set_return_listener')->once()->andReturnUsing(function (callable $handler) use ($channel): void {
            $this->handlers[spl_object_id($channel)]['returned'] = $handler;
        });

        return $channel;
    }

    public function test_enables_confirm_mode_once_per_channel_and_publishes_mandatory(): void
    {
        $message = new AMQPMessage('{}');
        $channel = $this->channel();
        $channel->shouldReceive('basic_publish')->twice()->with($message, '', 'notifications', true, false, null);
        $channel->shouldReceive('wait_for_pending_acks_returns')->twice()->with(5.0);

        $queue = $this->queue([$channel]);
        // The caller asks for mandatory=false; the confirming queue forces true.
        $queue->publish($message, '', 'notifications', false);
        $queue->publish($message, '', 'notifications', false);
    }

    public function test_a_nack_raises(): void
    {
        $channel = $this->channel();
        $channel->shouldReceive('basic_publish')->once();
        $channel->shouldReceive('wait_for_pending_acks_returns')->once()->andReturnUsing(function () use ($channel): void {
            ($this->handlers[spl_object_id($channel)]['nack'])(new AMQPMessage('{}'));
        });

        $this->expectException(PublishNotConfirmedException::class);
        $this->expectExceptionMessage('negatively acknowledged');

        $this->queue([$channel])->publish(new AMQPMessage('{}'), '', 'notifications');
    }

    public function test_an_unroutable_message_raises(): void
    {
        $channel = $this->channel();
        $channel->shouldReceive('basic_publish')->once();
        // The broker returns the message first and acks it afterwards.
        $channel->shouldReceive('wait_for_pending_acks_returns')->once()->andReturnUsing(function () use ($channel): void {
            ($this->handlers[spl_object_id($channel)]['returned'])(312, 'NO_ROUTE', '', 'gone', new AMQPMessage('{}'));
        });

        $this->expectException(PublishNotConfirmedException::class);
        $this->expectExceptionMessage('312 NO_ROUTE');

        $this->queue([$channel])->publish(new AMQPMessage('{}'), '', 'gone');
    }

    public function test_a_missing_confirm_raises_and_the_next_publish_uses_a_fresh_channel(): void
    {
        $first = $this->channel();
        $first->shouldReceive('basic_publish')->once();
        $first->shouldReceive('wait_for_pending_acks_returns')->once()->with(2.5)->andThrow(new AMQPTimeoutException('timed out'));
        $first->shouldReceive('close')->once();

        $second = $this->channel();
        $second->shouldReceive('basic_publish')->once();
        $second->shouldReceive('wait_for_pending_acks_returns')->once();

        $queue = $this->queue([$first, $second], timeout: 2.5);

        try {
            $queue->publish(new AMQPMessage('{}'), '', 'notifications');
            $this->fail('A timeout must raise.');
        } catch (PublishNotConfirmedException $e) {
            $this->assertStringContainsString('within 2.5 seconds', $e->getMessage());
        }

        $queue->publish(new AMQPMessage('{}'), '', 'notifications');
    }

    public function test_a_connection_error_drops_the_channel_and_is_rethrown(): void
    {
        $channel = $this->channel();
        $channel->shouldReceive('basic_publish')->once()->andThrow(new \RuntimeException('connection lost'));
        $channel->shouldReceive('close')->once()->andThrow(new \RuntimeException('already closed'));

        $this->expectExceptionMessage('connection lost');

        $this->queue([$channel])->publish(new AMQPMessage('{}'), '', 'notifications');
    }

    public function test_a_zero_timeout_falls_back_to_the_default(): void
    {
        $channel = $this->channel();
        $channel->shouldReceive('basic_publish')->once();
        // 0 would wait forever in php-amqplib.
        $channel->shouldReceive('wait_for_pending_acks_returns')->once()->with(5.0);

        $this->queue([$channel], timeout: 0.0)->publish(new AMQPMessage('{}'), '', 'notifications');
    }

    public function test_main_queue_arguments_route_failed_messages_to_the_dead_letter_queue(): void
    {
        $queue = $this->queue([], reroute: true);

        $this->assertSame(
            ['x-dead-letter-exchange' => '', 'x-dead-letter-routing-key' => 'notifications.failed'],
            $queue->queueArguments('notifications'),
        );
        $this->assertSame('notifications.failed', $queue->deadLetterQueue('notifications'));
    }

    public function test_without_reroute_there_is_no_dead_letter_queue(): void
    {
        $queue = $this->queue([]);

        $this->assertSame([], $queue->queueArguments('notifications'));
        $this->assertNull($queue->deadLetterQueue('notifications'));
    }
}

/** Hands out prepared channels and exposes the protected publish. */
class ChannelStubQueue extends ConfirmingRabbitMQQueue
{
    /** @var list<AMQPChannel> */
    public array $channels = [];

    public function publish(AMQPMessage $message, string $exchange, string $destination, bool $mandatory = true): void
    {
        $this->publishBasic($message, $exchange, $destination, $mandatory);
    }

    protected function createChannel(): AMQPChannel
    {
        return array_shift($this->channels) ?? throw new \LogicException('No channel prepared.');
    }
}
