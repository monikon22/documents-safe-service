<?php

namespace App\Services\Documents;

use App\Enums\DeletionReason;
use App\Models\Document;
use App\Support\Timestamp;
use Carbon\CarbonInterface;

/**
 * Outbox payload, schema "document.deleted.v1" (plan section 3.3).
 */
final class DeletionEventPayload
{
    public const SCHEMA = 'document.deleted.v1';

    /**
     * @return array<string, mixed>
     */
    public static function make(string $eventId, Document $document, DeletionReason $reason, CarbonInterface $deletedAt): array
    {
        return [
            'schema' => self::SCHEMA,
            'event_id' => $eventId,
            'document_id' => $document->id,
            'original_name' => $document->original_name,
            'extension' => $document->extension->value,
            'size_bytes' => $document->size_bytes,
            'reason' => $reason->value,
            'uploaded_at' => Timestamp::iso($document->uploaded_at),
            'deleted_at' => Timestamp::iso($deletedAt),
        ];
    }
}
