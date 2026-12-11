<?php

namespace App\Services\Documents;

final readonly class CleanupResult
{
    public function __construct(
        /** Expired documents this run claimed. */
        public int $claimed = 0,
        /** Expired documents that another process claimed first. */
        public int $lost = 0,
        /** Claimed documents whose file removal was retried successfully. */
        public int $reconciled = 0,
        /** File removals that failed and stay queued for the next run. */
        public int $failed = 0,
    ) {}

    /**
     * @return array<string, int>
     */
    public function toArray(): array
    {
        return [
            'claimed' => $this->claimed,
            'lost' => $this->lost,
            'reconciled' => $this->reconciled,
            'failed' => $this->failed,
        ];
    }
}
