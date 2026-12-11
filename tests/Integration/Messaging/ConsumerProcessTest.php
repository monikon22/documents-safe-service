<?php

namespace Tests\Integration\Messaging;

use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Concerns\UsesRabbitMQ;
use Tests\Fixtures\Jobs\SlowJob;
use Tests\TestCase;

/**
 * The real "rabbitmq:consume" command as a child process, with a job that
 * takes a few seconds: a graceful stop must finish and acknowledge it, a hard
 * kill must leave the message in the queue.
 */
class ConsumerProcessTest extends TestCase
{
    use UsesRabbitMQ;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        if (! extension_loaded('pcntl')) {
            $this->markTestSkipped('The consumer needs pcntl for graceful signals.');
        }

        $this->directory = sys_get_temp_dir().'/ds-consumer-'.Str::lower(Str::random(10));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->directory);

        parent::tearDown();
    }

    private ?Process $consumer = null;

    private function startConsumer(string $queue): Process
    {
        $process = new Process([
            PHP_BINARY, base_path('artisan'), 'rabbitmq:consume', 'rabbitmq',
            '--queue='.$queue, '--tries=1', '--timeout=60', '--sleep=1', '--prefetch-count=1',
        ], base_path());
        $process->start();

        return $this->consumer = $process;
    }

    private function waitFor(callable $condition, string $what, float $seconds = 30): void
    {
        $deadline = microtime(true) + $seconds;

        while (! $condition()) {
            if (microtime(true) > $deadline) {
                $this->fail("Timed out waiting for: $what\n".$this->consumer?->getOutput().$this->consumer?->getErrorOutput());
            }
            usleep(100_000);
        }
    }

    public function test_sigterm_lets_the_running_job_finish_and_the_worker_exits_cleanly(): void
    {
        $name = $this->declaredQueue();
        $this->broker()->push(new SlowJob($this->directory, 4), '', $name);

        $consumer = $this->startConsumer($name);

        try {
            $this->waitFor(fn () => is_file($this->directory.'/started'), 'the job to start');
            $consumer->signal(SIGTERM);

            $this->assertSame(0, $consumer->wait(), $consumer->getErrorOutput());
        } finally {
            $consumer->isRunning() && $consumer->stop(0, SIGKILL);
        }

        $this->assertFileExists($this->directory.'/finished', 'the job ran to the end');
        $this->assertSame(0, $this->broker()->size($name), 'and was acknowledged');
    }

    public function test_a_killed_worker_does_not_lose_the_message(): void
    {
        $name = $this->declaredQueue();
        $this->broker()->push(new SlowJob($this->directory, 30), '', $name);

        $consumer = $this->startConsumer($name);

        try {
            $this->waitFor(fn () => is_file($this->directory.'/started'), 'the job to start');
            $consumer->stop(0, SIGKILL);
        } finally {
            $consumer->isRunning() && $consumer->stop(0, SIGKILL);
        }

        $this->assertFileDoesNotExist($this->directory.'/finished');

        // Unacknowledged: the broker puts the message back when the connection drops.
        $this->waitFor(fn () => $this->broker()->size($name) === 1, 'the message to be redelivered', 15);
    }

    public function test_a_job_that_exceeds_its_timeout_is_dead_lettered_not_retried_forever(): void
    {
        $name = $this->declaredQueue();
        // failOnTimeout: the first timeout fails the job for good (retrying would only time out again).
        $this->broker()->push(new SlowJob($this->directory, 30, timeout: 2), '', $name);

        $consumer = $this->startConsumer($name);

        try {
            $this->waitFor(fn () => $this->broker()->size($name.'.failed') === 1, 'the timed out job in the dead-letter queue', 20);
        } finally {
            $consumer->stop(0, SIGKILL);
        }

        $this->assertFileDoesNotExist($this->directory.'/finished');
        $this->assertSame(0, $this->broker()->size($name));
    }
}
