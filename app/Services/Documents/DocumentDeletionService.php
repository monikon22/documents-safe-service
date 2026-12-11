<?php

namespace App\Services\Documents;

use App\Enums\DeletionReason;
use App\Models\Document;
use App\Models\DocumentDeletionEvent;
use App\Support\Timestamp;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * The one place that deletes documents, for manual and expired deletion.
 *
 * 1. Claim (one transaction): a conditional UPDATE marks the row deleted and
 *    the outbox row is inserted. Of any number of concurrent callers exactly
 *    one affects the row; the others get false and write nothing.
 * 2. After the commit the file is removed and purged_at is set. A missing
 *    file counts as removed. A failure is logged and left to the cleanup
 *    reconciliation (see DocumentCleanupService).
 */
class DocumentDeletionService
{
    /**
     * @return bool true when this call claimed the document; false when it
     *              does not exist, is already deleted, or does not qualify
     *              (manual: already expired; expired: not yet expired)
     */
    public function delete(string $id, DeletionReason $reason): bool
    {
        $document = $this->claim($id, $reason);

        if ($document === null) {
            return false;
        }

        $this->purge($document);

        return true;
    }

    /**
     * Removes the file of a claimed document and records purged_at.
     * Safe to repeat. Returns false when the file could not be removed.
     */
    public function purge(Document $document): bool
    {
        try {
            $disk = Storage::disk((string) config('documents.disk'));

            if ($disk->delete($document->storage_path) === false) {
                throw new DocumentStorageException('The storage refused to delete the file.');
            }

            Document::query()->whereKey($document->id)->whereNull('purged_at')
                ->update(['purged_at' => Timestamp::db(now())]);

            return true;
        } catch (Throwable $e) {
            Log::error('documents.purge_failed', [
                'document_id' => $document->id,
                'storage_path' => $document->storage_path,
                'exception' => $e,
            ]);

            return false;
        }
    }

    private function claim(string $id, DeletionReason $reason): ?Document
    {
        $now = now();

        return DB::transaction(function () use ($id, $reason, $now): ?Document {
            $claimed = Document::query()
                ->whereKey($id)
                ->whereNull('deleted_at')
                ->where('expires_at', $reason === DeletionReason::Manual ? '>' : '<=', Timestamp::db($now))
                ->update([
                    'deleted_at' => Timestamp::db($now),
                    'deletion_reason' => $reason->value,
                ]);

            if ($claimed === 0) {
                return null;
            }

            $document = Document::query()->findOrFail($id);
            $eventId = strtolower((string) Str::ulid());

            DocumentDeletionEvent::create([
                'id' => $eventId,
                'document_id' => $document->id,
                'payload' => DeletionEventPayload::make($eventId, $document, $reason, $now),
            ]);

            return $document;
        }, 3);
    }
}
