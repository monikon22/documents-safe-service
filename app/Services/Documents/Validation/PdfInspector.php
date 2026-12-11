<?php

namespace App\Services\Documents\Validation;

/**
 * Structural PDF check: the "%PDF-" header at offset 0 and the "%%EOF"
 * trailer within the last kilobyte. Reads only the two ends of the file.
 */
class PdfInspector
{
    private const TAIL_BYTES = 1024;

    /**
     * @throws InvalidDocumentException
     */
    public function inspect(string $path): void
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            throw new InvalidDocumentException('The uploaded file could not be read.');
        }

        try {
            if (fread($handle, 5) !== '%PDF-') {
                throw new InvalidDocumentException('The file is not a valid PDF document.');
            }

            $size = (int) fstat($handle)['size'];
            fseek($handle, max(0, $size - self::TAIL_BYTES));
            $tail = (string) fread($handle, self::TAIL_BYTES);

            if (! str_contains($tail, '%%EOF')) {
                throw new InvalidDocumentException('The PDF file is damaged or incomplete.');
            }
        } finally {
            fclose($handle);
        }
    }
}
