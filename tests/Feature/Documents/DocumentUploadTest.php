<?php

namespace Tests\Feature\Documents;

use App\Models\Document;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\InteractsWithDocuments;
use Tests\TestCase;

class DocumentUploadTest extends TestCase
{
    use InteractsWithDocuments;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('documents');
    }

    private function upload(UploadedFile $file): TestResponse
    {
        return $this->postJson('/api/documents', ['file' => $file]);
    }

    private function assertNothingStored(): void
    {
        $this->assertSame(0, Document::count());
        $this->assertSame([], Storage::disk('documents')->allFiles());
    }

    public function test_uploads_a_valid_pdf(): void
    {
        $response = $this->upload($this->fixtureUpload('sample.pdf', 'Quarterly report.pdf', 'application/pdf'));

        $response->assertCreated()
            ->assertJsonStructure(['data' => [
                'id', 'original_name', 'extension', 'mime_type', 'size_bytes', 'size_human',
                'uploaded_at', 'expires_at', 'expires_in_seconds',
            ]])
            ->assertJsonPath('data.original_name', 'Quarterly report.pdf')
            ->assertJsonPath('data.extension', 'pdf')
            ->assertJsonPath('data.mime_type', 'application/pdf')
            ->assertJsonPath('data.size_bytes', filesize($this->fixturePath('sample.pdf')));

        $document = Document::findOrFail($response->json('data.id'));

        $this->assertMatchesRegularExpression('#^documents/\d{4}/\d{2}/[0-9a-z]{26}\.pdf$#', $document->storage_path);
        Storage::disk('documents')->assertExists($document->storage_path);
        $this->assertSame(
            file_get_contents($this->fixturePath('sample.pdf')),
            Storage::disk('documents')->get($document->storage_path),
        );
    }

    public function test_uploads_a_valid_docx(): void
    {
        $response = $this->upload($this->fixtureUpload('sample.docx', 'Contract.DOCX'));

        $response->assertCreated()
            ->assertJsonPath('data.extension', 'docx')
            ->assertJsonPath('data.mime_type', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document')
            ->assertJsonPath('data.original_name', 'Contract.DOCX');

        $document = Document::findOrFail($response->json('data.id'));
        $this->assertStringEndsWith('.docx', $document->storage_path);
        Storage::disk('documents')->assertExists($document->storage_path);
    }

    public function test_the_client_mime_type_is_ignored(): void
    {
        // A genuine PDF announced as an image is accepted, stored as application/pdf.
        $this->upload($this->fixtureUpload('sample.pdf', 'a.pdf', 'image/png'))
            ->assertCreated()
            ->assertJsonPath('data.mime_type', 'application/pdf');

        // An executable announced as application/pdf is not.
        $this->upload($this->fixtureUpload('fake.pdf', 'b.pdf', 'application/pdf'))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('file');

        $this->assertSame(1, Document::count());
    }

    public function test_metadata_is_persisted_in_utc_with_microseconds(): void
    {
        config(['documents.retention_seconds' => 3600]);
        $this->travelTo(CarbonImmutable::parse('2026-12-11 12:00:00.123456', 'UTC'));

        $response = $this->upload($this->fixtureUpload('sample.pdf', 'a.pdf'))->assertCreated();

        $response->assertJsonPath('data.uploaded_at', '2026-12-11T12:00:00.123456Z')
            ->assertJsonPath('data.expires_at', '2026-12-11T13:00:00.123456Z')
            ->assertJsonPath('data.expires_in_seconds', 3600);

        $row = (array) DB::table('documents')->where('id', $response->json('data.id'))->first();

        $this->assertSame('2026-12-11 12:00:00.123456', $row['uploaded_at']);
        $this->assertSame('2026-12-11 13:00:00.123456', $row['expires_at']);
        $this->assertSame('a.pdf', $row['original_name']);
        $this->assertSame('pdf', $row['extension']);
        $this->assertSame(filesize($this->fixturePath('sample.pdf')), (int) $row['size_bytes']);
        $this->assertNull($row['deleted_at']);
        $this->assertNull($row['deletion_reason']);
        $this->assertNull($row['purged_at']);
        $this->assertNotNull($row['created_at']);
    }

    public function test_retention_follows_the_configuration(): void
    {
        config(['documents.retention_seconds' => 90]);
        $this->travelTo(CarbonImmutable::parse('2026-12-11 12:00:00', 'UTC'));

        $document = Document::findOrFail(
            $this->upload($this->fixtureUpload('sample.pdf'))->assertCreated()->json('data.id'),
        );

        $this->assertSame(90, (int) $document->uploaded_at->diffInSeconds($document->expires_at, true));
    }

    public function test_every_upload_gets_its_own_internal_name(): void
    {
        $paths = [];

        foreach (range(1, 3) as $ignored) {
            $id = $this->upload($this->fixtureUpload('sample.pdf', 'same-name.pdf'))->assertCreated()->json('data.id');
            $paths[] = Document::findOrFail($id)->storage_path;
        }

        $this->assertCount(3, array_unique($paths));

        foreach ($paths as $path) {
            $this->assertStringNotContainsString('same-name', $path);
        }
    }

    public function test_the_original_name_is_sanitised_and_never_reaches_the_path(): void
    {
        $response = $this->upload($this->fixtureUpload('sample.pdf', '../../../etc/cron.d/evil.pdf'))->assertCreated();

        $document = Document::findOrFail($response->json('data.id'));

        $this->assertSame('evil.pdf', $document->original_name);
        $this->assertStringNotContainsString('evil', $document->storage_path);
        $this->assertStringNotContainsString('..', $document->storage_path);
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function rejectedUploads(): array
    {
        return [
            'text file' => ['plain.txt', 'notes.txt', 'Only PDF and DOCX files are allowed.'],
            'executable' => ['fake.pdf', 'setup.exe', 'Only PDF and DOCX files are allowed.'],
            'executable renamed to pdf' => ['fake.pdf', 'invoice.pdf', 'Only PDF and DOCX'],
            'text renamed to docx' => ['plain.txt', 'letter.docx', 'Only PDF and DOCX'],
            'docx with a pdf name' => ['docx-content.pdf', 'report.pdf', 'content is a DOCX document'],
            'pdf with a docx name' => ['sample.pdf', 'report.docx', 'content is a PDF document'],
            'truncated docx' => ['corrupted.docx', 'corrupted.docx', 'damaged'],
            'docx with macros' => ['macro.docx', 'macro.docx', 'macros'],
            'zip bomb' => ['bomb.docx', 'bomb.docx', 'compression ratio'],
            'no extension' => ['sample.pdf', 'sample', 'Only PDF and DOCX files are allowed.'],
        ];
    }

    #[DataProvider('rejectedUploads')]
    public function test_rejects_invalid_uploads(string $fixture, string $clientName, string $message): void
    {
        $this->upload($this->fixtureUpload($fixture, $clientName, 'application/pdf'))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('file')
            ->assertJsonPath('errors.file.0', fn (string $error) => str_contains($error, $message));

        $this->assertNothingStored();
    }

    public function test_requires_a_file(): void
    {
        $this->postJson('/api/documents', [])
            ->assertUnprocessable()
            ->assertJsonPath('errors.file.0', 'Choose a PDF or DOCX file to upload.');

        $this->postJson('/api/documents', ['file' => 'not-a-file'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('file');
    }

    public function test_size_limit_is_exact_to_the_byte(): void
    {
        config(['documents.upload_max_bytes' => 4096]);

        $this->upload($this->contentUpload($this->pdfOfSize(4096), 'exact.pdf'))->assertCreated();

        $this->upload($this->contentUpload($this->pdfOfSize(4097), 'over.pdf'))
            ->assertUnprocessable()
            ->assertJsonPath('errors.file.0', 'The file is larger than the allowed 4 KB.');

        $this->assertSame(1, Document::count());
    }

    public function test_size_limit_works_for_values_that_are_not_kilobyte_multiples(): void
    {
        config(['documents.upload_max_bytes' => 1500]);

        $this->upload($this->contentUpload($this->pdfOfSize(1500), 'exact.pdf'))->assertCreated();
        $this->upload($this->contentUpload($this->pdfOfSize(1501), 'over.pdf'))->assertUnprocessable();
    }

    public function test_a_storage_failure_gives_a_clean_503_and_no_row(): void
    {
        config(['filesystems.disks.documents.root' => '/nonexistent/documents-root']);
        Storage::purge('documents');

        $response = $this->upload($this->fixtureUpload('sample.pdf'))
            ->assertStatus(503)
            ->assertExactJson(['message' => 'The document could not be stored. Please try again later.']);

        $this->assertStringNotContainsString('nonexistent', (string) $response->getContent());
        $this->assertSame(0, Document::count());
    }

    public function test_a_database_failure_removes_the_stored_file(): void
    {
        Document::creating(fn () => throw new RuntimeException('database is down'));

        $this->upload($this->fixtureUpload('sample.pdf'))->assertStatus(500);

        $this->assertSame([], Storage::disk('documents')->allFiles());
    }

    public function test_uploads_are_rate_limited_per_ip(): void
    {
        config(['documents.upload_rate_limit_per_minute' => 3]);

        foreach (range(1, 3) as $ignored) {
            $this->upload($this->fixtureUpload('sample.pdf'))->assertCreated();
        }

        $this->upload($this->fixtureUpload('sample.pdf'))
            ->assertStatus(429)
            ->assertHeader('Retry-After');

        // Another client has its own budget.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->postJson('/api/documents', ['file' => $this->fixtureUpload('sample.pdf')])
            ->assertCreated();

        $this->assertSame(4, Document::count());
    }

    public function test_listing_and_deleting_are_not_rate_limited_by_the_upload_limiter(): void
    {
        config(['documents.upload_rate_limit_per_minute' => 1]);

        foreach (range(1, 5) as $ignored) {
            $this->getJson('/api/documents')->assertOk();
        }
    }
}
