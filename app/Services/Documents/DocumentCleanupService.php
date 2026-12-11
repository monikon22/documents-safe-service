<?php

namespace App\Services\Documents;

use App\Enums\DeletionReason;
use App\Models\Document;

/**
 * One cleanup run: retry the file removal of documents that were claimed
 * earlier but not purged (one bounded batch), then claim expired documents in
 * bounded batches until none are left or the time budget is used up. A backlog
 * larger than one batch per minute therefore drains instead of growing.
 *
 * The logical expiry (expires_at) hides a document at once; this run is only
 * the physical cleanup, so a document can be unavailable for up to one
 * schedule interval before its file is gone.
 */
class DocumentCleanupService
{
    public function __construct(private readonly DocumentDeletionService $deletion) {}

    public function run(int $batchSize, int $timeBudgetSeconds = 0): CleanupResult
    {
        // hrtime keeps counting when tests freeze or move now().
        $deadline = hrtime(true) + max(0, $timeBudgetSeconds) * 1_000_000_000;

        // Reconciling first leaves the documents claimed below to the next
        // run, so a failed removal is not retried straight away.
        $reconciled = 0;
        $failed = 0;

        $pending = Document::query()->awaitingPurge()->orderBy('deleted_at')->limit($batchSize)->get();

        foreach ($pending as $document) {
            $this->deletion->purge($document) ? $reconciled++ : $failed++;
        }

        $claimed = 0;
        $lost = 0;

        do {
            $expired = Document::query()->expired()->orderBy('expires_at')->limit($batchSize)->pluck('id');

            foreach ($expired as $id) {
                $this->deletion->delete($id, DeletionReason::Expired) ? $claimed++ : $lost++;
            }
        } while ($expired->count() === $batchSize && hrtime(true) < $deadline);

        return new CleanupResult($claimed, $lost, $reconciled, $failed);
    }
}
