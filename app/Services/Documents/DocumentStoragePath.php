<?php

namespace App\Services\Documents;

use App\Enums\DocumentType;
use Carbon\CarbonInterface;

/**
 * Internal file location: documents/{Y}/{m}/{ulid}.{ext}. It is built from
 * the generated id, the upload month (UTC) and the detected type only, so no
 * client input ever reaches the path.
 */
final class DocumentStoragePath
{
    public static function for(string $id, DocumentType $type, CarbonInterface $uploadedAt): string
    {
        return sprintf('documents/%s/%s.%s', $uploadedAt->copy()->utc()->format('Y/m'), $id, $type->value);
    }
}
