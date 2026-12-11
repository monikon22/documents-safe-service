<?php

namespace App\Services\Documents\Validation;

use ZipArchive;

/**
 * Inspects a DOCX (an OOXML zip archive) without extracting anything.
 *
 * Only the central directory is read, plus [Content_Types].xml with a hard
 * size cap. Limits that protect against zip bombs and unsafe archives:
 *
 *  - the archive must open as a consistent zip (ZipArchive::CHECKCONS)
 *  - at most $maxEntries entries
 *  - at most $maxUncompressedBytes declared uncompressed bytes in total
 *  - no entry larger than RATIO_MIN_BYTES with a compression ratio above
 *    MAX_RATIO:1 (Office documents compress text 5:1 to 20:1; 100:1 on a
 *    megabyte-sized entry is a bomb)
 *  - no encrypted entries
 *  - no entry names with "..", absolute, drive-letter or backslash paths
 *  - [Content_Types].xml and word/document.xml must exist
 *  - no VBA project, no macro-enabled content types
 */
class DocxInspector
{
    public const MAX_RATIO = 100;

    public const RATIO_MIN_BYTES = 1024 * 1024;

    private const CONTENT_TYPES = '[Content_Types].xml';

    private const MAIN_PART = 'word/document.xml';

    public function __construct(
        private readonly int $maxEntries,
        private readonly int $maxUncompressedBytes,
    ) {}

    /**
     * @throws InvalidDocumentException
     */
    public function inspect(string $path): void
    {
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
            throw new InvalidDocumentException('The DOCX file is damaged or is not a valid Word document.');
        }

        try {
            $this->inspectArchive($zip);
        } finally {
            $zip->close();
        }
    }

    private function inspectArchive(ZipArchive $zip): void
    {
        if ($zip->numFiles > $this->maxEntries) {
            throw new InvalidDocumentException('The DOCX file contains too many parts.');
        }

        $total = 0;

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);

            if ($stat === false) {
                throw new InvalidDocumentException('The DOCX file is damaged or is not a valid Word document.');
            }

            $name = $stat['name'];
            $size = $stat['size'];

            if (! $this->isSafeName($name)) {
                throw new InvalidDocumentException('The DOCX file contains unsafe part names.');
            }

            if ($stat['encryption_method'] !== 0) {
                throw new InvalidDocumentException('Encrypted DOCX files are not supported.');
            }

            if (str_ends_with(strtolower($name), 'vbaproject.bin') || str_ends_with(strtolower($name), 'vbadata.xml')) {
                throw new InvalidDocumentException('DOCX files with macros are not allowed.');
            }

            $total += $size;

            if ($total > $this->maxUncompressedBytes) {
                throw new InvalidDocumentException('The DOCX file is too large once unpacked.');
            }

            if ($size > self::RATIO_MIN_BYTES && $size / max(1, $stat['comp_size']) > self::MAX_RATIO) {
                throw new InvalidDocumentException('The DOCX file has a suspicious compression ratio.');
            }
        }

        if ($zip->locateName(self::MAIN_PART) === false || $zip->locateName(self::CONTENT_TYPES) === false) {
            throw new InvalidDocumentException('The file is not a valid Word document.');
        }

        $this->assertNoMacroContentTypes($zip);
    }

    private function isSafeName(string $name): bool
    {
        if ($name === '' || str_contains($name, "\0") || str_contains($name, '\\') || str_starts_with($name, '/')) {
            return false;
        }

        if (preg_match('/^[A-Za-z]:/', $name) === 1) {
            return false;
        }

        return ! in_array('..', explode('/', $name), true);
    }

    private function assertNoMacroContentTypes(ZipArchive $zip): void
    {
        $limit = 1024 * 1024;
        $index = $zip->locateName(self::CONTENT_TYPES);
        $declared = (int) ($zip->statIndex((int) $index)['size'] ?? 0);

        if ($declared > $limit) {
            throw new InvalidDocumentException('The file is not a valid Word document.');
        }

        $stream = $zip->getStream(self::CONTENT_TYPES);

        if ($stream === false) {
            throw new InvalidDocumentException('The DOCX file is damaged or is not a valid Word document.');
        }

        $xml = (string) stream_get_contents($stream, $limit + 1);
        fclose($stream);

        if (strlen($xml) > $limit) {
            throw new InvalidDocumentException('The file is not a valid Word document.');
        }

        if (stripos($xml, 'macroEnabled') !== false || stripos($xml, 'vbaProject') !== false) {
            throw new InvalidDocumentException('DOCX files with macros are not allowed.');
        }
    }
}
