<?php

namespace Database\Factories;

use App\Enums\DeletionReason;
use App\Enums\DocumentType;
use App\Models\Document;
use App\Services\Documents\DocumentStoragePath;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Document>
 */
class DocumentFactory extends Factory
{
    protected $model = Document::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $id = strtolower((string) Str::ulid());
        $uploadedAt = now()->toImmutable();

        return [
            'id' => $id,
            'original_name' => 'report-'.Str::lower(Str::random(6)).'.pdf',
            'storage_path' => DocumentStoragePath::for($id, DocumentType::Pdf, $uploadedAt),
            'extension' => DocumentType::Pdf,
            'mime_type' => DocumentType::Pdf->mimeType(),
            'size_bytes' => 1234,
            'uploaded_at' => $uploadedAt,
            'expires_at' => $uploadedAt->addDay(),
        ];
    }

    /**
     * Uploaded at the given time, expiring one day later.
     */
    public function uploadedAt(CarbonInterface $at): static
    {
        return $this->state(fn () => [
            'uploaded_at' => $at,
            'expires_at' => $at->copy()->addDay(),
        ]);
    }

    public function expiresAt(CarbonInterface $at): static
    {
        return $this->state(fn () => ['expires_at' => $at]);
    }

    /**
     * Logically deleted: claimed, file not purged yet.
     */
    public function deleted(DeletionReason $reason = DeletionReason::Manual): static
    {
        return $this->state(fn () => [
            'deleted_at' => now(),
            'deletion_reason' => $reason,
        ]);
    }

    public function purged(): static
    {
        return $this->state(fn () => ['purged_at' => now()]);
    }
}
