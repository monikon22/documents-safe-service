<?php

namespace Tests\Feature;

use App\Models\Document;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\StagingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class StagingSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('documents');
    }

    public function test_seeds_two_active_documents_with_real_files(): void
    {
        $this->seed(StagingSeeder::class);

        $this->assertSame(2, Document::active()->count());

        foreach (Document::all() as $document) {
            Storage::disk('documents')->assertExists($document->storage_path);
            $this->assertSame($document->size_bytes, Storage::disk('documents')->size($document->storage_path));
        }

        $this->getJson('/api/documents')->assertJsonPath('meta.total', 2);
    }

    public function test_the_seeder_is_idempotent(): void
    {
        $this->seed(StagingSeeder::class);
        $this->seed(StagingSeeder::class);

        $this->assertSame(2, Document::count());
        $this->assertCount(2, Storage::disk('documents')->allFiles());
    }

    public function test_a_deleted_fixture_is_not_resurrected(): void
    {
        $this->seed(StagingSeeder::class);
        $this->deleteJson('/api/documents/'.Document::query()->orderBy('id')->firstOrFail()->id)->assertNoContent();

        $this->seed(StagingSeeder::class);

        $this->assertSame(2, Document::count());
        $this->assertSame(1, Document::active()->count());
    }

    public function test_the_seed_files_are_the_test_fixtures(): void
    {
        foreach (['sample.pdf', 'sample.docx'] as $name) {
            $this->assertFileEquals(base_path('tests/Fixtures/files/'.$name), base_path('database/seeders/fixtures/'.$name));
        }
    }

    public function test_the_database_seeder_skips_staging_data_in_production(): void
    {
        $this->app['env'] = 'production';

        $this->seed(DatabaseSeeder::class);

        $this->assertSame(0, Document::count());

        $this->app['env'] = 'staging';
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(2, Document::count());
    }
}
