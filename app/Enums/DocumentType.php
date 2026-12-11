<?php

namespace App\Enums;

/**
 * The two formats the service accepts. A value of this enum is only ever
 * produced by content inspection, never from a client-supplied name or MIME.
 */
enum DocumentType: string
{
    case Pdf = 'pdf';
    case Docx = 'docx';

    public function mimeType(): string
    {
        return match ($this) {
            self::Pdf => 'application/pdf',
            self::Docx => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        };
    }
}
