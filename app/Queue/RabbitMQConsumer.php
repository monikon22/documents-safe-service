<?php

namespace App\Queue;

use Illuminate\Queue\WorkerOptions;
use PhpAmqpLib\Exception\AMQPRuntimeException;
use PhpAmqpLib\Message\AMQPMessage;
use Throwable;
use VladimirYuldashev\LaravelQueueRabbitMQ\Consumer;
use VladimirYuldashev\LaravelQueueRabbitMQ\Queue\RabbitMQQueue;

/**
 * The consume loop of laravel-queue-rabbitmq 15.0.2 adapted to Laravel 13.46.
 *
 * The library's loop calls Worker::registerTimeoutHandler() with two
 * arguments and treats the result of stopIfNecessary() as an exit code. Since
 * Laravel 13.x they take four arguments and return [status, reason], so the
 * original loop dies with an ArgumentCountError on the first message (and
 * would never stop cleanly). This is the same loop with the current Worker
 * API; drop the class once the library follows the framework.
 *
 * Behaviour that matters here: SIGTERM/SIGINT only set a flag, so a running
 * job finishes and is acknowledged before the loop ends; stop() then closes
 * the connection, which returns anything unacknowledged to the queue.
 */
class RabbitMQConsumer extends Consumer
{
    /**
     * @param  string  $connectionName
     * @param  string  $queue
     */
    public function daemon($connectionName, $queue, WorkerOptions $options)
    {
        $supportsAsyncSignals = $this->supportsAsyncSignals();

        if ($supportsAsyncSignals) {
            $this->listenForSignals($connectionName, $queue, $options);
        }

        $lastRestart = $this->getTimestampOfLastQueueRestart();
        $startTime = $this->currentTime();
        $this->jobsProcessed = 0;

        $this->raiseWorkerStartingEvent($connectionName, $queue, $options);

        /** @var RabbitMQQueue $connection */
        $connection = $this->manager->connection($connectionName);

        $this->channel = $connection->getChannel();
        $this->channel->basic_qos($this->prefetchSize, $this->prefetchCount, false);

        $jobClass = $connection->getJobClass();
        $arguments = [];
        if ($this->maxPriority) {
            $arguments['priority'] = ['I', $this->maxPriority];
        }

        // Set while a message of the current loop iteration is handled.
        $currentJob = null;

        $this->channel->basic_consume(
            $queue,
            $this->consumerTag,
            false,
            false,
            false,
            false,
            function (AMQPMessage $message) use ($connection, $options, $connectionName, $queue, $jobClass, $supportsAsyncSignals, &$currentJob): void {
                $job = new $jobClass($this->container, $connection, $message, $connectionName, $queue);
                $currentJob = $job;

                if ($supportsAsyncSignals) {
                    $this->registerTimeoutHandler($connectionName, $queue, $job, $options);
                }

                $this->jobsProcessed++;

                $this->runJob($job, $connectionName, $options);

                $this->lastJobProcessedAt = $this->currentTime();

                if ($supportsAsyncSignals) {
                    $this->resetTimeoutHandler();
                }

                if ($options->rest > 0) {
                    $this->sleep($options->rest);
                }
            },
            null,
            $arguments
        );

        while ($this->channel->is_consuming()) {
            if (! $this->daemonShouldRun($options, $connectionName, $queue)) {
                $stop = $this->pauseWorker($options, $lastRestart, $startTime);

                if ($stop !== null) {
                    return $this->stop($stop[0], $options, $stop[1], $connectionName, $queue);
                }

                continue;
            }

            try {
                // Non-blocking: delivers at most the frames that already arrived.
                $this->channel->wait(null, true, (int) $options->timeout);
            } catch (AMQPRuntimeException $exception) {
                $this->exceptions->report($exception);

                $this->kill(self::EXIT_ERROR, $options);
            } catch (Throwable $exception) {
                $this->exceptions->report($exception);

                $this->stopWorkerIfLostConnection($exception);
            }

            if ($currentJob === null) {
                $this->sleep($options->sleep);
            }

            $stop = $this->stopIfNecessary($options, $lastRestart, $startTime, $currentJob);

            if ($stop !== null) {
                return $this->stop($stop[0], $options, $stop[1], $connectionName, $queue);
            }

            $currentJob = null;
        }

        return self::EXIT_SUCCESS;
    }
}
