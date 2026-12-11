<?php

namespace Tests\Feature\Documents;

use App\Models\Document;
use App\Models\DocumentDeletionEvent;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DocumentDeletionApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('documents');
    }

    private function documentWithFile(): Document
    {
        $document = Document::factory()->create();
        Storage::disk('documents')->put($document->storage_path, 'pdf bytes');

        return $document;
    }

    public function test_manual_deletion_removes_the_file_and_records_one_event(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 11:00:00.250000', 'UTC'));
        $document = $this->documentWithFile();

        $this->deleteJson("/api/documents/{$document->id}")->assertNoContent();

        $document->refresh();
        $this->assertNotNull($document->deleted_at);
        $this->assertSame('manual', $document->deletion_reason->value);
        $this->assertNotNull($document->purged_at);
        Storage::disk('documents')->assertMissing($document->storage_path);

        $event = DocumentDeletionEvent::query()->where('document_id', $document->id)->sole();
        // MySQL normalises the key order of JSON columns, so compare as a map.
        $this->assertEquals([
            'schema' => 'document.deleted.v1',
            'event_id' => $event->id,
            'document_id' => $document->id,
            'original_name' => $document->original_name,
            'extension' => 'pdf',
            'size_bytes' => 1234,
            'reason' => 'manual',
            'uploaded_at' => '2026-12-11T11:00:00.250000Z',
            'deleted_at' => '2026-12-11T11:00:00.250000Z',
        ], $event->payload);
        $this->assertSame(0, $event->attempts);
        $this->assertNull($event->published_at);
    }

    public function test_the_deleted_document_leaves_the_list(): void
    {
        $document = $this->documentWithFile();

        $this->deleteJson("/api/documents/{$document->id}")->assertNoContent();

        $this->getJson('/api/documents')->assertJsonPath('meta.total', 0);
    }

    public function test_deleting_a_nonexistent_document_is_a_404_without_event(): void
    {
        $this->deleteJson('/api/documents/01kc00000000000000000000zz')
            ->assertNotFound()
            ->assertJsonStructure(['message']);

        $this->deleteJson('/api/documents/not-a-ulid')->assertNotFound();

        $this->assertSame(0, DocumentDeletionEvent::count());
    }

    public function test_deleting_twice_is_a_404_the_second_time_and_keeps_one_event(): void
    {
        $document = $this->documentWithFile();

        $this->deleteJson("/api/documents/{$document->id}")->assertNoContent();
        $this->deleteJson("/api/documents/{$document->id}")->assertNotFound();

        $this->assertSame(1, DocumentDeletionEvent::count());
    }

    public function test_an_expired_document_cannot_be_deleted_manually(): void
    {
        $base = CarbonImmutable::parse('2026-12-11 10:00:00', 'UTC');
        $this->travelTo($base);
        $document = $this->documentWithFile();

        $this->travelTo($base->addDay());

        $this->deleteJson("/api/documents/{$document->id}")->assertNotFound();

        $this->assertSame(0, DocumentDeletionEvent::count());
        $this->assertNull($document->fresh()?->deleted_at);
        Storage::disk('documents')->assertExists($document->storage_path);
    }

    public function test_a_missing_physical_file_still_counts_as_deleted(): void
    {
        $document = Document::factory()->create();

        $this->deleteJson("/api/documents/{$document->id}")->assertNoContent();

        $this->assertNotNull($document->fresh()?->purged_at);
        $this->assertSame(1, DocumentDeletionEvent::count());
    }

    public function test_deletions_are_rate_limited_per_ip(): void
    {
        config(['documents.delete_rate_limit_per_minute' => 2]);

        foreach (range(1, 2) as $ignored) {
            $this->deleteJson("/api/documents/{$this->documentWithFile()->id}")->assertNoContent();
        }

        $this->deleteJson("/api/documents/{$this->documentWithFile()->id}")
            ->assertStatus(429)
            ->assertHeader('Retry-After');

        // Another client has its own budget.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->deleteJson("/api/documents/{$this->documentWithFile()->id}")
            ->assertNoContent();

        $this->assertSame(3, DocumentDeletionEvent::count());
    }
}
