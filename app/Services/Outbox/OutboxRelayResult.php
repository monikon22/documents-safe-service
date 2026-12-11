<?php

namespace App\Services\Outbox;

final readonly class OutboxRelayResult
{
    public function __construct(
        public int $selected = 0,
        public int $published = 0,
        public int $failed = 0,
    ) {}

    /**
     * @return array{selected: int, published: int, failed: int}
     */
    public function toArray(): array
    {
        return ['selected' => $this->selected, 'published' => $this->published, 'failed' => $this->failed];
    }
}
