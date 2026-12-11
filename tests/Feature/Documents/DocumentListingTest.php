<?php

namespace Tests\Feature\Documents;

use App\Models\Document;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DocumentListingTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_empty_list(): void
    {
        $this->getJson('/api/documents')
            ->assertOk()
            ->assertExactJson([
                'data' => [],
                'meta' => ['current_page' => 1, 'last_page' => 1, 'per_page' => 10, 'total' => 0],
            ]);
    }

    public function test_lists_newest_first_with_a_stable_tiebreak_on_id(): void
    {
        $base = CarbonImmutable::parse('2026-12-11 10:00:00', 'UTC');
        $this->travelTo($base);

        $old = Document::factory()->uploadedAt($base->subHours(2))->create(['id' => '01kc00000000000000000000aa']);
        $newest = Document::factory()->uploadedAt($base->subMinute())->create(['id' => '01kc00000000000000000000bb']);
        $tieLow = Document::factory()->uploadedAt($base->subHour())->create(['id' => '01kc00000000000000000000cc']);
        $tieHigh = Document::factory()->uploadedAt($base->subHour())->create(['id' => '01kc00000000000000000000dd']);

        $this->getJson('/api/documents')
            ->assertOk()
            ->assertJsonPath('data.*.id', [$newest->id, $tieHigh->id, $tieLow->id, $old->id]);
    }

    public function test_items_have_the_resource_shape(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00', 'UTC'));
        Document::factory()->create(['id' => '01kc00000000000000000000aa', 'original_name' => 'a.pdf']);

        $this->getJson('/api/documents')
            ->assertOk()
            ->assertJsonPath('data.0', [
                'id' => '01kc00000000000000000000aa',
                'original_name' => 'a.pdf',
                'extension' => 'pdf',
                'mime_type' => 'application/pdf',
                'size_bytes' => 1234,
                'size_human' => '1.2 KB',
                'uploaded_at' => '2026-12-11T10:00:00.000000Z',
                'expires_at' => '2026-12-12T10:00:00.000000Z',
                'expires_in_seconds' => 86400,
            ]);
    }

    public function test_paginates_with_exactly_the_contract_meta(): void
    {
        config(['documents.per_page' => 3]);
        $base = CarbonImmutable::parse('2026-12-11 10:00:00', 'UTC');
        $this->travelTo($base);

        foreach (range(1, 7) as $i) {
            Document::factory()->uploadedAt($base->subMinutes($i))->create();
        }

        $first = $this->getJson('/api/documents')->assertOk();
        $first->assertJsonCount(3, 'data')
            ->assertJsonPath('meta', ['current_page' => 1, 'last_page' => 3, 'per_page' => 3, 'total' => 7]);
        $this->assertSame(['data', 'meta'], array_keys($first->json()));

        $this->getJson('/api/documents?page=3')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.current_page', 3);

        $this->getJson('/api/documents?page=9')->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.total', 7);
    }

    public function test_the_page_size_comes_from_the_configuration(): void
    {
        Document::factory()->count(12)->create();

        $this->getJson('/api/documents')->assertJsonCount(10, 'data')->assertJsonPath('meta.per_page', 10);

        config(['documents.per_page' => 5]);

        $this->getJson('/api/documents')->assertJsonCount(5, 'data')->assertJsonPath('meta.per_page', 5);
    }

    public function test_expired_documents_disappear_at_once_even_before_cleanup(): void
    {
        $base = CarbonImmutable::parse('2026-12-11 10:00:00', 'UTC');
        $this->travelTo($base);

        $fresh = Document::factory()->create();
        $expired = Document::factory()->expiresAt($base->addSeconds(30))->create();

        $this->getJson('/api/documents')->assertJsonPath('meta.total', 2);

        $this->travelTo($base->addSeconds(30));

        $this->getJson('/api/documents')
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $fresh->id);

        $this->assertNull($expired->fresh()?->deleted_at, 'the row is untouched until the cleanup claims it');
    }

    public function test_deleted_documents_are_not_listed(): void
    {
        Document::factory()->deleted()->create();
        $active = Document::factory()->create();

        $this->getJson('/api/documents')
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $active->id);
    }

    public function test_active_scope_boundary(): void
    {
        $now = CarbonImmutable::parse('2026-12-11 10:00:00.500000', 'UTC');
        $this->travelTo($now);

        $justExpired = Document::factory()->expiresAt($now)->create();
        $justActive = Document::factory()->expiresAt($now->addMicrosecond())->create();

        $ids = Document::query()->active()->pluck('id')->all();

        $this->assertSame([$justActive->id], $ids);
        $this->assertSame([$justExpired->id], Document::query()->expired()->pluck('id')->all());
    }
}
