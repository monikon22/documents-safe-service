<?php

namespace App\Services\Documents;

use App\Enums\DocumentType;

/**
 * Turns a client-supplied file name into a safe display name. The result is
 * metadata only; it is never used to build a path.
 */
final class OriginalNameSanitizer
{
    public const MAX_LENGTH = 200;

    public static function sanitize(string $name, DocumentType $type): string
    {
        // Invalid UTF-8 would break the unicode patterns below.
        $name = mb_scrub($name, 'UTF-8');

        // Control characters, bidi overrides and line/paragraph separators.
        $name = (string) preg_replace('/[\p{Cc}\x{200E}\x{200F}\x{2028}\x{2029}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]/u', '', $name);

        // Basename only, whichever separator the client's platform used.
        $name = str_replace('\\', '/', $name);
        $name = substr($name, (int) strrpos('/'.$name, '/'));

        $name = (string) preg_replace('/\s+/u', ' ', $name);
        $name = (string) preg_replace('/^[\s.]+|[\s.]+$/u', '', $name);

        if ($name === '') {
            return 'document.'.$type->value;
        }

        return self::limit($name);
    }

    private static function limit(string $name): string
    {
        if (mb_strlen($name) <= self::MAX_LENGTH) {
            return $name;
        }

        $dot = mb_strrpos($name, '.');
        $extension = ($dot !== false && mb_strlen($name) - $dot <= 10) ? mb_substr($name, $dot) : '';

        return mb_substr($name, 0, self::MAX_LENGTH - mb_strlen($extension)).$extension;
    }
}
