<?php

namespace App\Services\Documents;

use App\Enums\DeletionReason;
use App\Models\Document;

/**
 * One cleanup run: claim a bounded batch of expired documents, then retry
 * the file removal of documents that were claimed earlier but not purged.
 *
 * The logical expiry (expires_at) hides a document at once; this run is only
 * the physical cleanup, so a document can be unavailable for up to one
 * schedule interval before its file is gone.
 */
class DocumentCleanupService
{
    public function __construct(private readonly DocumentDeletionService $deletion) {}

    public function run(int $batchSize): CleanupResult
    {
        $claimed = 0;
        $lost = 0;
        $failed = 0;
        $claimedIds = [];

        $expired = Document::query()->expired()->orderBy('expires_at')->limit($batchSize)->pluck('id');

        foreach ($expired as $id) {
            if ($this->deletion->delete($id, DeletionReason::Expired)) {
                $claimed++;
                $claimedIds[] = $id;
            } else {
                $lost++;
            }
        }

        $reconciled = 0;

        // Documents claimed in this run were just attempted; leave their
        // failures for the next run instead of retrying them straight away.
        $pending = Document::query()->awaitingPurge()
            ->whereNotIn('id', $claimedIds)
            ->orderBy('deleted_at')
            ->limit($batchSize)
            ->get();

        foreach ($pending as $document) {
            $this->deletion->purge($document) ? $reconciled++ : $failed++;
        }

        return new CleanupResult($claimed, $lost, $reconciled, $failed);
    }
}
