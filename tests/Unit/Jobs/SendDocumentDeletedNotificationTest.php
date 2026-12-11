<?php

namespace Tests\Unit\Jobs;

use App\Jobs\InvalidNotificationException;
use App\Jobs\SendDocumentDeletedNotification;
use App\Mail\DocumentDeletedMail;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Tests\TestCase;

class SendDocumentDeletedNotificationTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    public function test_retry_policy(): void
    {
        $job = new SendDocumentDeletedNotification(['event_id' => 'e']);

        $this->assertSame(5, $job->tries);
        $this->assertSame([10, 30, 60, 120], $job->backoff);
        $this->assertSame(45, $job->timeout);
        $this->assertTrue($job->failOnTimeout);
    }

    public function test_a_payload_of_another_schema_is_dead_lettered_without_retries_or_mail(): void
    {
        Mail::fake();
        $queueJob = Mockery::mock(Job::class);
        $queueJob->shouldReceive('fail')->once()->with(Mockery::type(InvalidNotificationException::class));

        $job = new SendDocumentDeletedNotification(['schema' => 'document.deleted.v9', 'event_id' => 'e']);
        $job->setJob($queueJob);
        $job->handle();

        Mail::assertNothingSent();
    }

    public function test_a_payload_without_event_id_is_dead_lettered(): void
    {
        Mail::fake();
        $queueJob = Mockery::mock(Job::class);
        $queueJob->shouldReceive('fail')->once();

        $job = new SendDocumentDeletedNotification(['schema' => 'document.deleted.v1']);
        $job->setJob($queueJob);
        $job->handle();

        Mail::assertNothingSent();
        Mail::assertNotQueued(DocumentDeletedMail::class);
    }
}
