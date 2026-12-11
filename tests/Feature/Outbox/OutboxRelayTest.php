<?php

namespace Tests\Feature\Outbox;

use App\Jobs\SendDocumentDeletedNotification;
use App\Models\DocumentDeletionEvent;
use App\Queue\MessagingTopology;
use App\Services\Outbox\OutboxRelay;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\QueueManager;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

/**
 * The broker is replaced by mocks here; tests/Integration/Messaging covers the
 * real one.
 */
class OutboxRelayTest extends TestCase
{
    use MockeryPHPUnitIntegration;
    use RefreshDatabase;

    private CarbonImmutable $base;

    /** @var MockInterface&Queue */
    private MockInterface $queue;

    /** @var MockInterface&QueueManager */
    private MockInterface $manager;

    /** @var MockInterface&MessagingTopology */
    private MockInterface $topology;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = CarbonImmutable::parse('2026-12-11 10:00:00', 'UTC');
        $this->travelTo($this->base);

        $this->queue = Mockery::mock(Queue::class);
        $this->manager = Mockery::mock(QueueManager::class);
        $this->topology = Mockery::mock(MessagingTopology::class);
    }

    private function relay(): OutboxRelay
    {
        return new OutboxRelay($this->manager, $this->topology, 'rabbitmq', 'notifications');
    }

    private function brokerAvailable(): void
    {
        $this->topology->shouldReceive('ensure')->with('rabbitmq', 'notifications');
        $this->manager->shouldReceive('connection')->with('rabbitmq')->andReturn($this->queue);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function outboxRow(array $attributes = []): DocumentDeletionEvent
    {
        $id = strtolower((string) Str::ulid());

        $row = DocumentDeletionEvent::create([
            'id' => $id,
            'document_id' => strtolower((string) Str::ulid()),
            'payload' => ['schema' => 'document.deleted.v1', 'event_id' => $id, 'reason' => 'manual'],
        ]);

        if ($attributes !== []) {
            $row->forceFill($attributes)->save();
        }

        return $row->fresh();
    }

    public function test_publishes_due_rows_and_marks_them_published(): void
    {
        $a = $this->outboxRow();
        $b = $this->outboxRow();
        $this->brokerAvailable();
        $pushed = [];
        $this->queue->shouldReceive('push')->twice()->andReturnUsing(function ($job, $data, $queue) use (&$pushed) {
            $pushed[] = [$job, $queue];
        });

        $result = $this->relay()->run(100);

        $this->assertSame(['selected' => 2, 'published' => 2, 'failed' => 0], $result->toArray());
        $this->assertContainsOnlyInstancesOf(SendDocumentDeletedNotification::class, array_column($pushed, 0));
        $this->assertSame([$a->id, $b->id], array_map(fn (array $p) => $p[0]->payload['event_id'], $pushed));
        $this->assertSame('notifications', $pushed[0][1]);
        $this->assertEquals($this->base, $a->fresh()->published_at);
        $this->assertNotNull($b->fresh()->published_at);
    }

    public function test_leaves_published_and_not_yet_due_rows_alone(): void
    {
        $this->outboxRow(['published_at' => $this->base->subHour()]);
        $waiting = $this->outboxRow(['attempts' => 2, 'next_attempt_at' => $this->base->addSeconds(30)]);
        $due = $this->outboxRow(['attempts' => 2, 'next_attempt_at' => $this->base->subSecond()]);
        $this->brokerAvailable();
        $this->queue->shouldReceive('push')->once();

        $result = $this->relay()->run(100);

        $this->assertSame(1, $result->published);
        $this->assertNotNull($due->fresh()->published_at);
        $this->assertNull($waiting->fresh()->published_at);
    }

    public function test_does_not_touch_the_broker_when_nothing_is_due(): void
    {
        $this->outboxRow(['next_attempt_at' => $this->base->addMinute()]);
        $this->manager->shouldNotReceive('connection');
        $this->topology->shouldNotReceive('ensure');

        $this->assertSame(0, $this->relay()->run(100)->selected);
    }

    public function test_respects_the_batch_size(): void
    {
        $this->outboxRow();
        $this->outboxRow();
        $this->outboxRow();
        $this->brokerAvailable();
        $this->queue->shouldReceive('push')->twice();

        $result = $this->relay()->run(2);

        $this->assertSame(2, $result->published);
        $this->assertSame(1, DocumentDeletionEvent::query()->whereNull('published_at')->count());
    }

    public function test_a_failed_publish_keeps_the_row_counts_the_attempt_and_stops_the_batch(): void
    {
        Log::spy();
        $first = $this->outboxRow();
        $second = $this->outboxRow();
        $this->brokerAvailable();
        $this->queue->shouldReceive('push')->once()->andThrow(new RuntimeException('broker is down'));

        $result = $this->relay()->run(100);

        $this->assertSame(['selected' => 2, 'published' => 0, 'failed' => 1], $result->toArray());

        $first = $first->fresh();
        $this->assertNull($first->published_at);
        $this->assertSame(1, $first->attempts);
        $this->assertEquals($this->base->addSeconds(5), $first->next_attempt_at);
        $this->assertSame('RuntimeException: broker is down', $first->last_error);

        // The rest of the batch is untouched and due again at the next run.
        $second = $second->fresh();
        $this->assertSame(0, $second->attempts);
        $this->assertNull($second->next_attempt_at);

        Log::shouldHaveReceived('error')->with('outbox.publish_failed', Mockery::on(
            fn (array $context) => $context['event_id'] === $first->id && $context['attempts'] === 1,
        ))->once();
    }

    public function test_repeated_failures_back_off_and_never_drop_the_row(): void
    {
        $row = $this->outboxRow();
        $this->brokerAvailable();
        $this->queue->shouldReceive('push')->andThrow(new RuntimeException('still down'));

        $expected = [5, 10, 20, 40, 80, 160, 300, 300];
        foreach ($expected as $i => $seconds) {
            $this->travelTo($this->base->addDays($i + 1));
            $this->relay()->run(100);

            $row = $row->fresh();
            $this->assertSame($i + 1, $row->attempts);
            $this->assertEquals(now()->addSeconds($seconds), $row->next_attempt_at);
            $this->assertNull($row->published_at);
        }
    }

    public function test_a_failed_row_is_published_by_a_later_run_once_the_broker_is_back(): void
    {
        $row = $this->outboxRow();
        $this->brokerAvailable();
        $this->queue->shouldReceive('push')->once()->andThrow(new RuntimeException('down'));
        $this->queue->shouldReceive('push')->once();

        $this->relay()->run(100);

        $this->travelTo($this->base->addSeconds(4));
        $this->assertSame(0, $this->relay()->run(100)->selected, 'still in backoff');

        $this->travelTo($this->base->addSeconds(5));
        $this->assertSame(1, $this->relay()->run(100)->published);
        $this->assertNotNull($row->fresh()->published_at);
    }

    public function test_a_topology_failure_counts_as_a_failed_attempt(): void
    {
        $row = $this->outboxRow();
        $this->topology->shouldReceive('ensure')->once()->andThrow(new RuntimeException('PRECONDITION_FAILED'));
        $this->manager->shouldNotReceive('connection');

        $this->assertSame(1, $this->relay()->run(100)->failed);
        $this->assertSame(1, $row->fresh()->attempts);
        $this->assertStringContainsString('PRECONDITION_FAILED', (string) $row->fresh()->last_error);
    }

    public function test_the_stored_error_is_truncated(): void
    {
        $row = $this->outboxRow();
        $this->brokerAvailable();
        $this->queue->shouldReceive('push')->andThrow(new RuntimeException(str_repeat('x', 5000)));

        $this->relay()->run(100);

        $this->assertSame(1000, mb_strlen((string) $row->fresh()->last_error));
    }

    public function test_the_command_validates_the_batch_option(): void
    {
        $this->artisan('outbox:relay', ['--batch' => '0'])->assertExitCode(2);
        $this->artisan('outbox:relay', ['--batch' => 'abc'])->assertExitCode(2);
    }

    public function test_the_command_reports_what_it_did(): void
    {
        $this->outboxRow();
        $this->brokerAvailable();
        $this->queue->shouldReceive('push')->once();
        $this->app->instance(OutboxRelay::class, $this->relay());

        $this->artisan('outbox:relay', ['--batch' => '10'])
            ->expectsOutput('selected=1 published=1 failed=0')
            ->assertSuccessful();
    }

    public function test_the_relay_is_scheduled_every_ten_seconds_with_a_short_mutex(): void
    {
        /** @var Event|null $event */
        $event = collect(app(Schedule::class)->events())
            ->first(fn (Event $e) => str_contains($e->command ?? '', 'outbox:relay'));

        $this->assertNotNull($event, 'outbox:relay is not scheduled');
        $this->assertSame(10, $event->repeatSeconds);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(1, $event->expiresAt);
        $this->assertTrue($event->onOneServer);
    }
}
