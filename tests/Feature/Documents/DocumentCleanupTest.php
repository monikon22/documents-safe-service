<?php

namespace Tests\Feature\Documents;

use App\Enums\DeletionReason;
use App\Models\Document;
use App\Models\DocumentDeletionEvent;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DocumentCleanupTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $base;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('documents');
        $this->base = CarbonImmutable::parse('2026-12-11 10:00:00', 'UTC');
        $this->travelTo($this->base);
    }

    private function documentWithFile(?CarbonImmutable $expiresAt = null): Document
    {
        $factory = Document::factory();

        if ($expiresAt !== null) {
            $factory = $factory->expiresAt($expiresAt);
        }

        $document = $factory->create();
        Storage::disk('documents')->put($document->storage_path, 'bytes');

        return $document;
    }

    public function test_claims_expired_documents_with_reason_expired_and_removes_their_files(): void
    {
        $expired = $this->documentWithFile($this->base->addHour());
        $active = $this->documentWithFile($this->base->addHours(3));

        $this->travelTo($this->base->addHours(2));

        $this->artisan('documents:cleanup')->expectsOutput('claimed=1 lost=0 reconciled=0 failed=0')->assertSuccessful();

        $expired->refresh();
        $this->assertSame(DeletionReason::Expired, $expired->deletion_reason);
        $this->assertNotNull($expired->deleted_at);
        $this->assertNotNull($expired->purged_at);
        Storage::disk('documents')->assertMissing($expired->storage_path);

        $event = DocumentDeletionEvent::query()->where('document_id', $expired->id)->sole();
        $this->assertSame('expired', $event->payload['reason']);

        $active->refresh();
        $this->assertNull($active->deleted_at);
        Storage::disk('documents')->assertExists($active->storage_path);
        $this->assertSame(1, DocumentDeletionEvent::count());
    }

    public function test_a_document_is_not_claimed_before_its_expiry(): void
    {
        $document = $this->documentWithFile($this->base->addSecond());

        $this->artisan('documents:cleanup')->assertSuccessful();

        $this->assertNull($document->fresh()?->deleted_at);

        $this->travelTo($this->base->addSecond());
        $this->artisan('documents:cleanup')->assertSuccessful();

        $this->assertNotNull($document->fresh()?->deleted_at);
    }

    public function test_running_twice_creates_no_second_event(): void
    {
        $this->documentWithFile($this->base->subMinute());

        $this->artisan('documents:cleanup')->expectsOutput('claimed=1 lost=0 reconciled=0 failed=0');
        $this->artisan('documents:cleanup')->expectsOutput('claimed=0 lost=0 reconciled=0 failed=0');

        $this->assertSame(1, DocumentDeletionEvent::count());
    }

    public function test_respects_the_batch_size_and_takes_the_oldest_first(): void
    {
        $documents = [];

        foreach (range(1, 5) as $i) {
            $documents[$i] = $this->documentWithFile($this->base->subMinutes(10 - $i));
        }

        $this->artisan('documents:cleanup', ['--batch' => 2, '--budget' => 0])->expectsOutput('claimed=2 lost=0 reconciled=0 failed=0');

        $this->assertNotNull($documents[1]->fresh()?->deleted_at);
        $this->assertNotNull($documents[2]->fresh()?->deleted_at);
        $this->assertNull($documents[3]->fresh()?->deleted_at);
        $this->assertSame(2, DocumentDeletionEvent::count());

        $this->artisan('documents:cleanup', ['--batch' => 2, '--budget' => 0])->expectsOutput('claimed=2 lost=0 reconciled=0 failed=0');
        $this->artisan('documents:cleanup', ['--batch' => 2, '--budget' => 0])->expectsOutput('claimed=1 lost=0 reconciled=0 failed=0');

        $this->assertSame(5, DocumentDeletionEvent::count());
    }

    public function test_drains_a_backlog_larger_than_one_batch_within_the_budget(): void
    {
        $documents = [];

        foreach (range(1, 5) as $i) {
            $documents[$i] = $this->documentWithFile($this->base->subMinutes(10 - $i));
        }

        $this->artisan('documents:cleanup', ['--batch' => 2, '--budget' => 30])
            ->expectsOutput('claimed=5 lost=0 reconciled=0 failed=0')
            ->assertSuccessful();

        foreach ($documents as $document) {
            $this->assertNotNull($document->fresh()?->purged_at);
        }

        $this->assertSame(5, DocumentDeletionEvent::count());
    }

    public function test_a_backlog_that_fills_the_last_batch_exactly_ends_cleanly(): void
    {
        foreach (range(1, 4) as $i) {
            $this->documentWithFile($this->base->subMinutes(10 - $i));
        }

        $this->artisan('documents:cleanup', ['--batch' => 2, '--budget' => 30])
            ->expectsOutput('claimed=4 lost=0 reconciled=0 failed=0');
    }

    public function test_the_budget_defaults_to_the_configuration(): void
    {
        config(['documents.cleanup_batch_size' => 2, 'documents.cleanup_time_budget_seconds' => 0]);

        foreach (range(1, 3) as $i) {
            $this->documentWithFile($this->base->subMinutes($i));
        }

        $this->artisan('documents:cleanup')->expectsOutput('claimed=2 lost=0 reconciled=0 failed=0');

        config(['documents.cleanup_time_budget_seconds' => 30]);

        $this->artisan('documents:cleanup')->expectsOutput('claimed=1 lost=0 reconciled=0 failed=0');
    }

    public function test_the_reconciliation_keeps_one_bounded_batch_per_run(): void
    {
        foreach (range(1, 3) as $i) {
            $document = Document::factory()->deleted(DeletionReason::Manual)->create();
            Storage::disk('documents')->put($document->storage_path, 'bytes');
        }

        $this->artisan('documents:cleanup', ['--batch' => 2, '--budget' => 30])
            ->expectsOutput('claimed=0 lost=0 reconciled=2 failed=0');
    }

    public function test_rejects_an_invalid_budget_option(): void
    {
        foreach (['-1', 'abc', '1.5'] as $value) {
            $this->artisan('documents:cleanup', ['--budget' => $value])->assertExitCode(2);
        }
    }

    public function test_the_batch_defaults_to_the_configuration(): void
    {
        config(['documents.cleanup_batch_size' => 1, 'documents.cleanup_time_budget_seconds' => 0]);

        $this->documentWithFile($this->base->subMinutes(2));
        $this->documentWithFile($this->base->subMinutes(1));

        $this->artisan('documents:cleanup')->expectsOutput('claimed=1 lost=0 reconciled=0 failed=0');
    }

    public function test_rejects_an_invalid_batch_option(): void
    {
        foreach (['0', '-3', 'abc', '1.5'] as $value) {
            $this->artisan('documents:cleanup', ['--batch' => $value])->assertExitCode(2);
        }
    }

    public function test_a_missing_physical_file_does_not_stop_the_cleanup(): void
    {
        $gone = Document::factory()->expiresAt($this->base->subMinute())->create();
        $other = $this->documentWithFile($this->base->subMinute());

        $this->artisan('documents:cleanup')->expectsOutput('claimed=2 lost=0 reconciled=0 failed=0');

        $this->assertNotNull($gone->fresh()?->purged_at);
        $this->assertNotNull($other->fresh()?->purged_at);
    }

    public function test_reconciles_documents_that_were_claimed_but_not_purged(): void
    {
        $document = Document::factory()->deleted(DeletionReason::Manual)->create();
        Storage::disk('documents')->put($document->storage_path, 'bytes');

        $this->artisan('documents:cleanup')->expectsOutput('claimed=0 lost=0 reconciled=1 failed=0');

        $this->assertNotNull($document->fresh()?->purged_at);
        Storage::disk('documents')->assertMissing($document->storage_path);
        $this->assertSame(0, DocumentDeletionEvent::count(), 'reconciliation never writes events');
    }

    public function test_a_failed_removal_is_retried_by_the_next_run(): void
    {
        $document = Document::factory()->expiresAt($this->base->subMinute())->create();
        // A directory in the place of the file cannot be unlinked.
        Storage::disk('documents')->put($document->storage_path.'/blocker', 'x');

        $this->artisan('documents:cleanup')->expectsOutput('claimed=1 lost=0 reconciled=0 failed=0');

        $document->refresh();
        $this->assertNotNull($document->deleted_at, 'the logical deletion stands');
        $this->assertNull($document->purged_at);
        $this->assertSame(1, DocumentDeletionEvent::count());

        $this->artisan('documents:cleanup')->expectsOutput('claimed=0 lost=0 reconciled=0 failed=1');

        Storage::disk('documents')->deleteDirectory($document->storage_path);
        Storage::disk('documents')->put($document->storage_path, 'bytes');

        $this->artisan('documents:cleanup')->expectsOutput('claimed=0 lost=0 reconciled=1 failed=0');

        $this->assertNotNull($document->fresh()?->purged_at);
        $this->assertSame(1, DocumentDeletionEvent::count());
    }

    public function test_the_scheduler_runs_it_every_minute_without_overlap_on_one_server(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($event) => str_contains((string) $event->command, 'documents:cleanup'));

        $this->assertCount(1, $events);

        $event = $events->first();
        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(10, $event->expiresAt);
        $this->assertTrue($event->onOneServer);
    }
}
