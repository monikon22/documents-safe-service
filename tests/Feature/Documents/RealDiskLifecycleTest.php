<?php

namespace Tests\Feature\Documents;

use App\Models\Document;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\InteractsWithDocuments;
use Tests\TestCase;

/**
 * The other document tests use Storage::fake; this one runs the whole
 * upload, listing and deletion cycle against a real directory.
 */
class RealDiskLifecycleTest extends TestCase
{
    use InteractsWithDocuments;
    use RefreshDatabase;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/documents-safe-test-'.bin2hex(random_bytes(4));
        mkdir($this->root);

        config(['filesystems.disks.documents.root' => $this->root]);
        Storage::purge('documents');
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->root);

        parent::tearDown();
    }

    public function test_upload_and_delete_touch_the_real_filesystem(): void
    {
        $id = $this->postJson('/api/documents', ['file' => $this->fixtureUpload('sample.pdf', 'a.pdf')])
            ->assertCreated()
            ->json('data.id');

        $path = $this->root.'/'.Document::findOrFail($id)->storage_path;

        $this->assertFileExists($path);
        $this->assertSame(file_get_contents($this->fixturePath('sample.pdf')), file_get_contents($path));
        $this->assertSame(0600, fileperms($path) & 0777, 'private visibility: no group or world access');

        $this->getJson('/api/documents')->assertJsonPath('meta.total', 1);

        $this->deleteJson("/api/documents/$id")->assertNoContent();

        $this->assertFileDoesNotExist($path);
        $this->assertNotNull(Document::findOrFail($id)->purged_at);
    }
}
