<?php

/**
 * Regenerates the upload fixtures in tests/Fixtures/files. The output is
 * byte-for-byte reproducible (fixed zip timestamps, no random data).
 *
 * The test image has no bind mount, so mount the fixtures directory to get
 * the files back on the host (from the repository root, in WSL or Linux):
 *
 *   bash scripts/compose.sh staging --test run --rm -T --no-deps \
 *     -v "$PWD/tests/Fixtures:/app/tests/Fixtures" tests \
 *     php tests/Fixtures/generate-fixtures.php
 *
 * Valid:    sample.pdf, sample.docx
 * Invalid:  fake.pdf (Windows executable named .pdf), corrupted.docx
 *           (truncated zip), macro.docx (VBA project), bomb.docx (20 MiB of
 *           zeros that deflate to a few kilobytes), plain.txt, docx-content.pdf
 *           (a DOCX with a .pdf name)
 */
const FIXED_TIME = 1767225600; // 2026-01-01 00:00:00 UTC

$target = $argv[1] ?? __DIR__.'/files';

if (! is_dir($target) && ! mkdir($target, 0777, true)) {
    fwrite(STDERR, "Cannot create $target\n");
    exit(1);
}

function samplePdf(): string
{
    $text = 'BT /F1 18 Tf 72 760 Td (Documents Safe sample document) Tj ET';
    $objects = [
        '<< /Type /Catalog /Pages 2 0 R >>',
        '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
        '<< /Length '.strlen($text)." >>\nstream\n$text\nendstream",
        '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
    ];

    $pdf = "%PDF-1.4\n";
    $offsets = [];

    foreach ($objects as $i => $object) {
        $offsets[] = strlen($pdf);
        $pdf .= ($i + 1)." 0 obj\n$object\nendobj\n";
    }

    $xref = strlen($pdf);
    $pdf .= "xref\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";

    foreach ($offsets as $offset) {
        $pdf .= sprintf("%010d 00000 n \n", $offset);
    }

    return $pdf.'trailer << /Size '.(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
}

/**
 * @param  array<string, string>  $extra  additional parts
 * @param  array<string, string>  $overrides  replaces default parts
 */
function docx(array $extra = [], array $overrides = []): string
{
    $parts = $overrides + [
        '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            .'</Types>',
        '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            .'</Relationships>',
        'word/document.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'
            .'<w:p><w:r><w:t>Documents Safe sample document</w:t></w:r></w:p>'
            .'</w:body></w:document>',
    ];

    return zip($parts + $extra);
}

/**
 * @param  array<string, string>  $entries
 */
function zip(array $entries): string
{
    $path = tempnam(sys_get_temp_dir(), 'fx');
    unlink($path);

    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::CREATE | ZipArchive::EXCL);

    foreach ($entries as $name => $content) {
        $zip->addFromString($name, $content);
        $zip->setCompressionName($name, ZipArchive::CM_DEFLATE);
        $zip->setMtimeName($name, FIXED_TIME);
    }

    $zip->close();
    $bytes = file_get_contents($path);
    unlink($path);

    return $bytes;
}

$sampleDocx = docx();

$files = [
    'sample.pdf' => samplePdf(),
    'sample.docx' => $sampleDocx,
    'fake.pdf' => "MZ\x90\x00\x03\x00\x00\x00\x04\x00\x00\x00\xff\xff\x00\x00\xb8\x00\x00\x00\x00\x00\x00\x00@\x00"
        .str_repeat("\x00", 40).'This program cannot be run in DOS mode.'.str_repeat("\x00", 200),
    'corrupted.docx' => substr($sampleDocx, 0, (int) (strlen($sampleDocx) * 0.6)),
    'macro.docx' => docx(
        ['word/vbaProject.bin' => "\xd0\xcf\x11\xe0\xa1\xb1\x1a\xe1".str_repeat('VBA', 64)],
        ['[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Default Extension="bin" ContentType="application/vnd.ms-office.vbaProject"/>'
            .'<Override PartName="/word/document.xml" ContentType="application/vnd.ms-word.document.macroEnabled.main+xml"/>'
            .'</Types>'],
    ),
    'bomb.docx' => docx(['word/media/padding.bin' => str_repeat("\0", 20 * 1024 * 1024)]),
    'plain.txt' => "This is a plain text file, not a document.\n",
    'docx-content.pdf' => $sampleDocx,
];

foreach ($files as $name => $bytes) {
    file_put_contents("$target/$name", $bytes);
    printf("%-18s %8d bytes  %s\n", $name, strlen($bytes), hash('sha256', $bytes));
}
