<?php

namespace App\Services\Documents;

use App\Enums\DocumentType;
use App\Models\Document;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Stores an already validated upload: file first, then the row. If the row
 * cannot be inserted, the stored file is removed again.
 */
class DocumentUploadService
{
    /**
     * @param  DocumentType  $type  as found by content inspection, not from the client
     *
     * @throws DocumentStorageException when the file cannot be written
     */
    public function store(UploadedFile $file, DocumentType $type): Document
    {
        $uploadedAt = now()->toImmutable();
        $id = strtolower((string) Str::ulid());
        $path = DocumentStoragePath::for($id, $type, $uploadedAt);

        $this->write($file, $path);

        try {
            return Document::create([
                'id' => $id,
                'original_name' => OriginalNameSanitizer::sanitize($file->getClientOriginalName(), $type),
                'storage_path' => $path,
                'extension' => $type,
                'mime_type' => $type->mimeType(),
                'size_bytes' => (int) $file->getSize(),
                'uploaded_at' => $uploadedAt,
                'expires_at' => $uploadedAt->addSeconds((int) config('documents.retention_seconds')),
            ]);
        } catch (Throwable $e) {
            $this->discard($path);

            throw $e;
        }
    }

    private function write(UploadedFile $file, string $path): void
    {
        $stream = @fopen((string) $file->getRealPath(), 'rb');

        if ($stream === false) {
            throw new DocumentStorageException('The uploaded file could not be read.');
        }

        try {
            $written = Storage::disk((string) config('documents.disk'))->writeStream($path, $stream);
        } catch (Throwable $e) {
            $this->discard($path);

            throw new DocumentStorageException('The document could not be written to storage.', 0, $e);
        } finally {
            fclose($stream);
        }

        if ($written === false) {
            $this->discard($path);

            throw new DocumentStorageException('The document could not be written to storage.');
        }
    }

    /**
     * Best effort: the original error is the one worth reporting.
     */
    private function discard(string $path): void
    {
        try {
            Storage::disk((string) config('documents.disk'))->delete($path);
        } catch (Throwable) {
            // Left behind; nothing references it.
        }
    }
}
