<?php

namespace App\Services\Outbox;

/**
 * Delay before the next publish attempt of an outbox row.
 *
 * seconds(n) = min(MAX, BASE * 2^(n - 1)) for the n-th failed attempt:
 * 5, 10, 20, 40, 80, 160, 300, 300, ... The attempts are unbounded (an event
 * is never dropped); the cap keeps the wait after a long outage short.
 */
final class OutboxBackoff
{
    public const BASE_SECONDS = 5;

    public const MAX_SECONDS = 300;

    public static function seconds(int $attempts): int
    {
        // 2^6 * BASE already exceeds the cap; the clamp only prevents overflow.
        $exponent = min(max($attempts, 1) - 1, 16);

        return min(self::MAX_SECONDS, self::BASE_SECONDS * (2 ** $exponent));
    }
}
