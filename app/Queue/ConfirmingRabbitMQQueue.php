<?php

namespace App\Queue;

use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;
use VladimirYuldashev\LaravelQueueRabbitMQ\Queue\QueueConfig;
use VladimirYuldashev\LaravelQueueRabbitMQ\Queue\RabbitMQQueue;

/**
 * laravel-queue-rabbitmq with publisher confirms.
 *
 * The library publishes fire-and-forget. This class puts the main channel into
 * confirm mode and publishes every message (new jobs and delayed retries alike)
 * with mandatory=true, then waits for the broker. A nack, a basic.return
 * (unroutable) or a missing confirm raises PublishNotConfirmedException, so the
 * caller never treats an unconfirmed message as published.
 *
 * Configured through the connection option "worker" and the option
 * "options.queue.confirm_timeout" (seconds, > 0).
 */
class ConfirmingRabbitMQQueue extends RabbitMQQueue
{
    private const DEFAULT_CONFIRM_TIMEOUT = 5.0;

    private float $confirmTimeout;

    /** The channel that is already in confirm mode. */
    private ?AMQPChannel $confirmChannel = null;

    private bool $nacked = false;

    /** @var array{code: int, text: string}|null */
    private ?array $returned = null;

    public function __construct(QueueConfig $config)
    {
        parent::__construct($config);

        $timeout = (float) ($config->getOptions()['confirm_timeout'] ?? self::DEFAULT_CONFIRM_TIMEOUT);
        // 0 would mean "wait forever" in php-amqplib.
        $this->confirmTimeout = $timeout > 0 ? $timeout : self::DEFAULT_CONFIRM_TIMEOUT;
    }

    /**
     * The main channel is the only one that publishes, so confirm mode is
     * enabled here, once per channel. Short-lived helper channels (passive
     * declares) come from createChannel() and stay in normal mode.
     *
     * @param  bool  $forceNew
     */
    public function getChannel($forceNew = false): AMQPChannel
    {
        $channel = parent::getChannel($forceNew);

        if ($this->confirmChannel !== $channel) {
            $channel->confirm_select();
            // The handlers only record. Throwing inside them would leave the
            // channel's pending-confirm bookkeeping dirty (a return is followed by an ack).
            $channel->set_nack_handler(function (AMQPMessage $message): void {
                $this->nacked = true;
            });
            $channel->set_return_listener(function (int $code, string $text): void {
                $this->returned = ['code' => $code, 'text' => $text];
            });
            $this->confirmChannel = $channel;
        }

        return $channel;
    }

    /**
     * @param  AMQPMessage  $msg
     * @param  string|null  $exchange
     * @param  string  $destination
     * @param  bool  $mandatory  ignored, always true here
     * @param  bool  $immediate
     * @param  int|null  $ticket
     *
     * @throws PublishNotConfirmedException
     */
    protected function publishBasic($msg, $exchange = '', $destination = '', $mandatory = false, $immediate = false, $ticket = null): void
    {
        $channel = $this->getChannel();
        $this->forgetOutcome();

        try {
            $channel->basic_publish($msg, $exchange, $destination, true, false, $ticket);
            $channel->wait_for_pending_acks_returns($this->confirmTimeout);
        } catch (AMQPTimeoutException $e) {
            $this->discardChannel();

            throw PublishNotConfirmedException::timedOut($destination, $this->confirmTimeout, $e);
        } catch (\Throwable $e) {
            $this->discardChannel();

            throw $e;
        }

        [$nacked, $returned] = $this->outcome();

        if ($returned !== null) {
            throw PublishNotConfirmedException::returned($destination, $returned['code'], $returned['text']);
        }

        if ($nacked) {
            throw PublishNotConfirmedException::nacked($destination);
        }
    }

    private function forgetOutcome(): void
    {
        $this->nacked = false;
        $this->returned = null;
    }

    /**
     * @return array{bool, array{code: int, text: string}|null}
     */
    private function outcome(): array
    {
        return [$this->nacked, $this->returned];
    }

    /**
     * Arguments of the main queue exactly as the library declares it itself
     * (dead-letter routing when reroute_failed is on). Topology uses them so
     * a later declaration by the library can never conflict.
     *
     * @return array<string, mixed>
     */
    public function queueArguments(string $queue): array
    {
        return $this->getQueueArguments($queue);
    }

    /**
     * Name of the dead-letter queue of $queue, or null without reroute_failed.
     * Only the default exchange is supported as dead-letter target.
     */
    public function deadLetterQueue(string $queue): ?string
    {
        if (! $this->getRabbitMQConfig()->isRerouteFailed()) {
            return null;
        }

        if ($this->getFailedExchange() !== '') {
            throw new \LogicException('Only the default exchange is supported as the dead-letter exchange.');
        }

        return $this->getFailedRoutingKey($queue);
    }

    /**
     * Declares a durable queue on a throw-away channel: a failed declaration
     * (PRECONDITION_FAILED closes the channel) must not break the main one.
     *
     * @param  array<string, mixed>  $arguments
     */
    public function declareDurableQueue(string $name, array $arguments = []): void
    {
        $channel = $this->createChannel();

        try {
            $channel->queue_declare($name, false, true, false, false, false, new AMQPTable($arguments));
        } finally {
            if ($channel->is_open()) {
                $channel->close();
            }
        }
    }

    /**
     * Drops the main channel after a failed publish: a late ack or return
     * must not be mistaken for the confirmation of the next message.
     */
    private function discardChannel(): void
    {
        $channel = $this->channel;
        $this->channel = null;
        $this->confirmChannel = null;

        try {
            $channel?->close();
        } catch (\Throwable) {
            // The connection may already be gone.
        }
    }
}
