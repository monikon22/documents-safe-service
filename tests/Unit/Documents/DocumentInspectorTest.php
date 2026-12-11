<?php

namespace Tests\Unit\Documents;

use App\Enums\DocumentType;
use App\Services\Documents\Validation\DocumentInspector;
use App\Services\Documents\Validation\InvalidDocumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\InteractsWithDocuments;
use Tests\TestCase;

class DocumentInspectorTest extends TestCase
{
    use InteractsWithDocuments;

    private function inspector(): DocumentInspector
    {
        return app(DocumentInspector::class);
    }

    public function test_detects_pdf_and_docx_from_content(): void
    {
        $this->assertSame(DocumentType::Pdf, $this->inspector()->inspect($this->fixturePath('sample.pdf')));
        $this->assertSame(DocumentType::Docx, $this->inspector()->inspect($this->fixturePath('sample.docx')));
    }

    public function test_the_name_does_not_matter_only_the_content(): void
    {
        $this->assertSame(
            DocumentType::Docx,
            $this->inspector()->inspect($this->fixturePath('docx-content.pdf')),
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function rejectedFixtures(): array
    {
        return [
            'executable named pdf' => ['fake.pdf', 'Only PDF and DOCX'],
            'plain text' => ['plain.txt', 'Only PDF and DOCX'],
            'truncated docx' => ['corrupted.docx', 'damaged'],
            'macro docx' => ['macro.docx', 'macros'],
            'zip bomb docx' => ['bomb.docx', 'compression ratio'],
        ];
    }

    #[DataProvider('rejectedFixtures')]
    public function test_rejects_invalid_fixtures(string $fixture, string $message): void
    {
        $this->expectException(InvalidDocumentException::class);
        $this->expectExceptionMessageMatches('/'.preg_quote($message, '/').'/');

        $this->inspector()->inspect($this->fixturePath($fixture));
    }

    public function test_rejects_a_pdf_without_the_eof_trailer(): void
    {
        $this->expectException(InvalidDocumentException::class);
        $this->expectExceptionMessage('damaged or incomplete');

        $this->inspector()->inspect($this->temporaryFile("%PDF-1.4\n".str_repeat('x', 5000)));
    }

    public function test_rejects_a_pdf_whose_eof_marker_is_not_near_the_end(): void
    {
        $this->expectException(InvalidDocumentException::class);

        $this->inspector()->inspect($this->temporaryFile("%PDF-1.4\n%%EOF\n".str_repeat('x', 5000)));
    }

    public function test_rejects_a_zip_that_is_not_a_docx(): void
    {
        $this->expectException(InvalidDocumentException::class);
        $this->expectExceptionMessage('not a valid Word document');

        $this->inspector()->inspect($this->zipFile(['readme.txt' => 'hello']));
    }

    public function test_rejects_an_empty_file(): void
    {
        $this->expectException(InvalidDocumentException::class);

        $this->inspector()->inspect($this->temporaryFile(''));
    }
}
