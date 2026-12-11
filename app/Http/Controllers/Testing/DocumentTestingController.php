<?php

namespace App\Http\Controllers\Testing;

use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Services\Documents\DocumentCleanupService;
use App\Support\Timestamp;
use Illuminate\Http\JsonResponse;

/**
 * Staging and test helpers for the end-to-end tests. The routes exist only
 * when TESTING_ENDPOINTS_ENABLED=true outside production (routes/testing.php).
 */
class DocumentTestingController extends Controller
{
    /**
     * Moves the expiry of an active document into the past. The document is
     * unavailable at once; its file stays until the next cleanup.
     */
    public function expire(string $id): JsonResponse
    {
        $expiresAt = now()->subSecond();

        $updated = Document::query()->active()->whereKey($id)
            ->update(['expires_at' => Timestamp::db($expiresAt)]);

        abort_if($updated === 0, 404);

        return response()->json(['data' => ['id' => $id, 'expires_at' => Timestamp::iso($expiresAt)]]);
    }

    /**
     * Runs one cleanup synchronously, like the scheduler would.
     */
    public function cleanup(DocumentCleanupService $cleanup): JsonResponse
    {
        $result = $cleanup->run((int) config('documents.cleanup_batch_size'), (int) config('documents.cleanup_time_budget_seconds'));

        return response()->json(['data' => $result->toArray()]);
    }
}
