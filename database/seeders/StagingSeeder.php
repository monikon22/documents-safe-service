<?php

namespace Database\Seeders;

use App\Enums\DocumentType;
use App\Models\Document;
use App\Services\Documents\DocumentStoragePath;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;

/**
 * Staging fixtures: two active documents backed by real files on the
 * documents disk. The staging init service runs this on every start, so it
 * is idempotent: a document is skipped when its row exists in any state
 * (including deleted), which means expired fixtures are not brought back
 * until the database volume is recreated.
 *
 * The files come from database/seeders/fixtures, which the image build
 * copies from tests/Fixtures/files (single source of truth).
 */
class StagingSeeder extends Seeder
{
    /** Valid ULIDs with a readable prefix, so the rows are easy to spot. */
    private const DOCUMENTS = [
        '01seed00000000000000000pdf' => ['sample.pdf', DocumentType::Pdf, 'Sample PDF.pdf'],
        '01seed00000000000000000dcx' => ['sample.docx', DocumentType::Docx, 'Sample DOCX.docx'],
    ];

    public function run(): void
    {
        $disk = Storage::disk((string) config('documents.disk'));
        $now = now()->toImmutable();

        foreach (self::DOCUMENTS as $id => [$fixture, $type, $name]) {
            if (Document::query()->whereKey($id)->exists()) {
                continue;
            }

            $contents = (string) file_get_contents(__DIR__.'/fixtures/'.$fixture);
            $path = DocumentStoragePath::for($id, $type, $now);

            $disk->put($path, $contents);

            Document::create([
                'id' => $id,
                'original_name' => $name,
                'storage_path' => $path,
                'extension' => $type,
                'mime_type' => $type->mimeType(),
                'size_bytes' => strlen($contents),
                'uploaded_at' => $now,
                'expires_at' => $now->addSeconds((int) config('documents.retention_seconds')),
            ]);
        }
    }
}
