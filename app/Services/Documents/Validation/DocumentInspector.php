<?php

namespace App\Services\Documents\Validation;

use App\Enums\DocumentType;
use finfo;

/**
 * Decides what an uploaded file really is. The client-supplied name and MIME
 * type are never looked at: magic bytes pick the candidate type, libmagic
 * (finfo) must agree, and the matching structural inspector must accept it.
 */
class DocumentInspector
{
    /**
     * finfo results accepted per type. libmagic reports a DOCX as the Office
     * type or as a plain zip, depending on the order of the zip entries.
     */
    private const FINFO_MIME = [
        'pdf' => ['application/pdf'],
        'docx' => [
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/zip',
        ],
    ];

    public function __construct(
        private readonly PdfInspector $pdf,
        private readonly DocxInspector $docx,
    ) {}

    /**
     * @throws InvalidDocumentException
     */
    public function inspect(string $path): DocumentType
    {
        $type = $this->detectByMagicBytes($path);

        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);

        if (! in_array($mime, self::FINFO_MIME[$type->value], true)) {
            throw new InvalidDocumentException('Only PDF and DOCX documents are allowed.');
        }

        match ($type) {
            DocumentType::Pdf => $this->pdf->inspect($path),
            DocumentType::Docx => $this->docx->inspect($path),
        };

        return $type;
    }

    private function detectByMagicBytes(string $path): DocumentType
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            throw new InvalidDocumentException('The uploaded file could not be read.');
        }

        $head = (string) fread($handle, 5);
        fclose($handle);

        return match (true) {
            $head === '%PDF-' => DocumentType::Pdf,
            str_starts_with($head, "PK\x03\x04") => DocumentType::Docx,
            default => throw new InvalidDocumentException('Only PDF and DOCX documents are allowed.'),
        };
    }
}
