<?php

namespace Tests\Feature\Notifications;

use App\Jobs\InvalidNotificationException;
use App\Jobs\SendDocumentDeletedNotification;
use App\Mail\DocumentDeletedMail;
use App\Models\NotificationDelivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Tests\TestCase;

class SendDocumentDeletedNotificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['documents.notification_email' => 'ops@example.test']);
        Mail::fake();
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(string $eventId = '01j00000000000000000000evt'): array
    {
        return [
            'schema' => 'document.deleted.v1',
            'event_id' => $eventId,
            'document_id' => '01j00000000000000000000doc',
            'original_name' => 'report.pdf',
            'extension' => 'pdf',
            'size_bytes' => 10,
            'reason' => 'expired',
            'uploaded_at' => '2026-12-11T10:00:00.000000Z',
            'deleted_at' => '2026-12-11T11:00:00.000000Z',
        ];
    }

    public function test_sends_the_mail_to_the_configured_recipient_and_records_the_delivery(): void
    {
        (new SendDocumentDeletedNotification($this->payload()))->handle();

        Mail::assertSent(DocumentDeletedMail::class, fn (DocumentDeletedMail $mail) => $mail->hasTo('ops@example.test')
            && $mail->payload['reason'] === 'expired');
        Mail::assertNotQueued(DocumentDeletedMail::class);
        $this->assertDatabaseHas('notification_deliveries', ['event_id' => '01j00000000000000000000evt']);
    }

    public function test_a_second_delivery_of_the_same_event_sends_nothing(): void
    {
        Log::spy();

        (new SendDocumentDeletedNotification($this->payload()))->handle();
        (new SendDocumentDeletedNotification($this->payload()))->handle();

        Mail::assertSentCount(1);
        $this->assertSame(1, NotificationDelivery::query()->count());
        Log::shouldHaveReceived('info')->with('notifications.duplicate_skipped', \Mockery::on(
            fn (array $context) => $context['event_id'] === '01j00000000000000000000evt',
        ))->once();
    }

    public function test_different_events_are_both_sent(): void
    {
        (new SendDocumentDeletedNotification($this->payload('01j00000000000000000000aaa')))->handle();
        (new SendDocumentDeletedNotification($this->payload('01j00000000000000000000bbb')))->handle();

        Mail::assertSentCount(2);
    }

    public function test_the_dedupe_record_survives_a_concurrent_insert(): void
    {
        // Another consumer recorded the event between our check and our insert.
        $job = new SendDocumentDeletedNotification($this->payload());
        $job->handle();

        NotificationDelivery::query()->insertOrIgnore([
            'event_id' => '01j00000000000000000000evt',
            'delivered_at' => now()->format('Y-m-d H:i:s.u'),
            'created_at' => now()->format('Y-m-d H:i:s.u'),
        ]);

        $this->assertSame(1, NotificationDelivery::query()->count());
    }

    public function test_a_missing_recipient_fails_loudly_and_records_nothing(): void
    {
        config(['documents.notification_email' => null]);

        try {
            (new SendDocumentDeletedNotification($this->payload()))->handle();
            $this->fail('A missing NOTIFICATION_EMAIL must raise.');
        } catch (InvalidNotificationException $e) {
            $this->assertStringContainsString('NOTIFICATION_EMAIL', $e->getMessage());
        }

        Mail::assertNothingSent();
        $this->assertSame(0, NotificationDelivery::query()->count());
    }

    public function test_an_invalid_recipient_fails_loudly(): void
    {
        config(['documents.notification_email' => 'not-an-address']);

        $this->expectException(InvalidNotificationException::class);

        (new SendDocumentDeletedNotification($this->payload()))->handle();
    }

    public function test_a_mail_error_leaves_no_dedupe_record_so_the_retry_sends_again(): void
    {
        Mail::shouldReceive('to')->once()->andThrow(new RuntimeException('smtp down'));

        try {
            (new SendDocumentDeletedNotification($this->payload()))->handle();
            $this->fail('The mail error must propagate to the queue worker.');
        } catch (RuntimeException $e) {
            $this->assertSame('smtp down', $e->getMessage());
        }

        $this->assertSame(0, NotificationDelivery::query()->count());
    }

    public function test_failed_logs_a_structured_error(): void
    {
        Log::spy();
        $exception = new RuntimeException('gave up');

        (new SendDocumentDeletedNotification($this->payload()))->failed($exception);

        Log::shouldHaveReceived('error')->with('notifications.failed', \Mockery::on(
            fn (array $context) => $context['event_id'] === '01j00000000000000000000evt'
                && $context['document_id'] === '01j00000000000000000000doc'
                && $context['exception'] === $exception,
        ))->once();
    }
}
