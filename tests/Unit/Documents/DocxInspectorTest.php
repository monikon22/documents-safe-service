<?php

namespace Tests\Unit\Documents;

use App\Services\Documents\Validation\DocxInspector;
use App\Services\Documents\Validation\InvalidDocumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\InteractsWithDocuments;
use Tests\TestCase;

class DocxInspectorTest extends TestCase
{
    use InteractsWithDocuments;

    private function inspector(int $entries = 1000, int $bytes = 104857600): DocxInspector
    {
        return new DocxInspector($entries, $bytes);
    }

    public function test_accepts_a_minimal_docx(): void
    {
        $this->inspector()->inspect($this->zipFile($this->docxEntries()));

        $this->addToAssertionCount(1);
    }

    public function test_the_container_binding_uses_the_configured_limits(): void
    {
        config(['documents.docx_max_entries' => 3]);

        $this->expectException(InvalidDocumentException::class);
        $this->expectExceptionMessage('too many parts');

        app(DocxInspector::class)->inspect($this->zipFile($this->docxEntries(['word/a.xml' => 'a'])));
    }

    public function test_rejects_more_entries_than_allowed(): void
    {
        $this->expectException(InvalidDocumentException::class);
        $this->expectExceptionMessage('too many parts');

        $this->inspector(entries: 3)->inspect($this->zipFile($this->docxEntries(['word/a.xml' => 'a'])));
    }

    public function test_accepts_exactly_the_maximum_number_of_entries(): void
    {
        $this->inspector(entries: 3)->inspect($this->zipFile($this->docxEntries()));

        $this->addToAssertionCount(1);
    }

    public function test_rejects_too_much_uncompressed_data(): void
    {
        $this->expectException(InvalidDocumentException::class);
        $this->expectExceptionMessage('too large once unpacked');

        $entries = $this->docxEntries(['word/media/a.bin' => random_bytes(2048)]);

        $this->inspector(bytes: 2000)->inspect($this->zipFile($entries));
    }

    public function test_rejects_an_extreme_compression_ratio(): void
    {
        $this->expectException(InvalidDocumentException::class);
        $this->expectExceptionMessage('compression ratio');

        // 2 MiB of zeros deflate to a couple of kilobytes.
        $entries = $this->docxEntries(['word/media/zeros.bin' => str_repeat("\0", 2 * 1024 * 1024)]);

        $this->inspector()->inspect($this->zipFile($entries));
    }

    public function test_a_small_entry_with_a_high_ratio_is_not_a_bomb(): void
    {
        // Below the 1 MiB threshold the ratio is not checked.
        $entries = $this->docxEntries(['word/media/zeros.bin' => str_repeat("\0", 512 * 1024)]);

        $this->inspector()->inspect($this->zipFile($entries));

        $this->addToAssertionCount(1);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unsafeNames(): array
    {
        return [
            'parent directory' => ['../evil.xml'],
            'nested parent directory' => ['word/../../evil.xml'],
            'absolute path' => ['/etc/passwd'],
            'backslash' => ['word\\evil.xml'],
            'drive letter' => ['C:/evil.xml'],
        ];
    }

    #[DataProvider('unsafeNames')]
    public function test_rejects_unsafe_entry_names(string $name): void
    {
        $this->expectException(InvalidDocumentException::class);
        $this->expectExceptionMessage('unsafe part names');

        $this->inspector()->inspect($this->zipFile($this->docxEntries([$name => 'x'])));
    }

    public function test_dots_inside_a_name_are_fine(): void
    {
        $this->inspector()->inspect($this->zipFile($this->docxEntries(['word/some..file.xml' => 'x'])));

        $this->addToAssertionCount(1);
    }

    public function test_rejects_encrypted_entries(): void
    {
        $this->expectException(InvalidDocumentException::class);
        $this->expectExceptionMessage('Encrypted');

        $this->inspector()->inspect($this->zipFile($this->docxEntries(), encryptWithPassword: 'secret'));
    }

    public function test_rejects_a_vba_project(): void
    {
        $this->expectException(InvalidDocumentException::class);
        $this->expectExceptionMessage('macros');

        $this->inspector()->inspect($this->zipFile($this->docxEntries(['word/vbaProject.bin' => 'x'])));
    }

    public function test_rejects_macro_enabled_content_types(): void
    {
        $this->expectException(InvalidDocumentException::class);
        $this->expectExceptionMessage('macros');

        $entries = $this->docxEntries([
            '[Content_Types].xml' => '<Types><Override PartName="/word/document.xml" ContentType="application/vnd.ms-word.document.macroEnabled.main+xml"/></Types>',
        ]);

        $this->inspector()->inspect($this->zipFile($entries));
    }

    public function test_requires_the_main_document_part(): void
    {
        $this->expectException(InvalidDocumentException::class);
        $this->expectExceptionMessage('not a valid Word document');

        $entries = $this->docxEntries();
        unset($entries['word/document.xml']);

        $this->inspector()->inspect($this->zipFile($entries));
    }

    public function test_requires_the_content_types_part(): void
    {
        $this->expectException(InvalidDocumentException::class);

        $entries = $this->docxEntries();
        unset($entries['[Content_Types].xml']);

        $this->inspector()->inspect($this->zipFile($entries));
    }

    public function test_rejects_oversized_content_types(): void
    {
        $this->expectException(InvalidDocumentException::class);

        $entries = $this->docxEntries(['[Content_Types].xml' => '<Types>'.str_repeat(' ', 1024 * 1024 + 10).'</Types>']);

        $this->inspector()->inspect($this->zipFile($entries));
    }

    public function test_rejects_something_that_is_not_a_zip(): void
    {
        $this->expectException(InvalidDocumentException::class);
        $this->expectExceptionMessage('damaged');

        $this->inspector()->inspect($this->temporaryFile("PK\x03\x04 definitely not a zip"));
    }
}
