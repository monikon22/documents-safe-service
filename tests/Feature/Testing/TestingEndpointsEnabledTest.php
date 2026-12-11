<?php

namespace Tests\Feature\Testing;

use App\Enums\DeletionReason;
use App\Models\Document;
use App\Models\DocumentDeletionEvent;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TestingEndpointsEnabledTest extends TestCase
{
    use BootsWithTestingEndpointSettings;
    use RefreshDatabase;

    protected function endpointsEnabled(): bool
    {
        return true;
    }

    protected function environmentName(): string
    {
        return 'staging';
    }

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('documents');
    }

    public function test_the_routes_exist_and_are_outside_the_web_group(): void
    {
        foreach (['testing.documents.expire', 'testing.cleanup'] as $name) {
            $route = Route::getRoutes()->getByName($name);

            $this->assertNotNull($route, $name);
            $this->assertSame([], $route->gatherMiddleware(), "$name must not use session or CSRF middleware");
        }
    }

    public function test_expire_hides_the_document_at_once_and_leaves_the_file(): void
    {
        $document = Document::factory()->create();
        Storage::disk('documents')->put($document->storage_path, 'bytes');

        $this->postJson("/_testing/documents/{$document->id}/expire")
            ->assertOk()
            ->assertJsonPath('data.id', $document->id);

        $this->getJson('/api/documents')->assertJsonPath('meta.total', 0);
        $this->assertNull($document->fresh()?->deleted_at);
        Storage::disk('documents')->assertExists($document->storage_path);
    }

    public function test_only_the_testing_routes_skip_csrf(): void
    {
        // The environment here is not "testing", so CSRF protection is active:
        // the web-group API rejects a token-less request, the testing routes
        // (outside the group) do not need one.
        $document = Document::factory()->create();

        $this->deleteJson("/api/documents/{$document->id}")->assertStatus(419);
        $this->postJson("/_testing/documents/{$document->id}/expire")->assertOk();
    }

    public function test_expire_ignores_unknown_and_inactive_documents(): void
    {
        $this->postJson('/_testing/documents/01kc00000000000000000000zz/expire')->assertNotFound();

        $deleted = Document::factory()->deleted()->create();
        $this->postJson("/_testing/documents/{$deleted->id}/expire")->assertNotFound();
    }

    public function test_cleanup_runs_synchronously(): void
    {
        $document = Document::factory()->expiresAt(CarbonImmutable::now('UTC')->subMinute())->create();
        Storage::disk('documents')->put($document->storage_path, 'bytes');

        $this->postJson('/_testing/cleanup')
            ->assertOk()
            ->assertExactJson(['data' => ['claimed' => 1, 'lost' => 0, 'reconciled' => 0, 'failed' => 0]]);

        Storage::disk('documents')->assertMissing($document->storage_path);
        $this->assertSame(DeletionReason::Expired, $document->fresh()?->deletion_reason);
        $this->assertSame('expired', DocumentDeletionEvent::query()->sole()->payload['reason']);
    }
}
