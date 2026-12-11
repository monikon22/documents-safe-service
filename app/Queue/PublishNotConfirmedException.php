<?php

namespace App\Queue;

use RuntimeException;
use Throwable;

/**
 * The broker did not take responsibility for a published message.
 *
 * The message may or may not be in the queue (a timeout is ambiguous), so
 * callers treat it as "not published" and retry; duplicates are acceptable
 * because the consumer is idempotent.
 */
final class PublishNotConfirmedException extends RuntimeException
{
    public static function nacked(string $routingKey): self
    {
        return new self(sprintf('The broker negatively acknowledged (nack) a message for "%s".', $routingKey));
    }

    public static function returned(string $routingKey, int $replyCode, string $replyText): self
    {
        return new self(sprintf('The broker returned an unroutable message for "%s": %d %s.', $routingKey, $replyCode, $replyText));
    }

    public static function timedOut(string $routingKey, float $seconds, ?Throwable $previous = null): self
    {
        return new self(sprintf('No publisher confirm for "%s" within %s seconds.', $routingKey, $seconds), 0, $previous);
    }
}
