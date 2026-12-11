<?php

namespace Tests\Unit\Documents;

use App\Enums\DocumentType;
use App\Services\Documents\OriginalNameSanitizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class OriginalNameSanitizerTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function names(): array
    {
        return [
            'plain' => ['report.pdf', 'report.pdf'],
            'unix traversal' => ['../../etc/passwd.pdf', 'passwd.pdf'],
            'windows traversal' => ['..\\..\\Windows\\win.pdf', 'win.pdf'],
            'windows drive path' => ['C:\\Users\\me\\Report.PDF', 'Report.PDF'],
            'absolute path' => ['/var/www/shell.pdf', 'shell.pdf'],
            'mixed separators' => ['a/b\\c/d.docx', 'd.docx'],
            'control characters' => ["re\x00port\x1f.pdf\n", 'report.pdf'],
            'bidi override' => ["invoice\u{202E}fdp.exe", 'invoicefdp.exe'],
            'unicode is kept' => ['Отчёт за 2026 год 📄.pdf', 'Отчёт за 2026 год 📄.pdf'],
            'whitespace runs' => ["  many   spaces \t here.pdf  ", 'many spaces here.pdf'],
            'leading and trailing dots' => ['...hidden.pdf...', 'hidden.pdf'],
            'html is left as plain text' => ['<img src=x onerror=alert(1)>.pdf', '<img src=x onerror=alert(1)>.pdf'],
        ];
    }

    #[DataProvider('names')]
    public function test_sanitizes(string $input, string $expected): void
    {
        $this->assertSame($expected, OriginalNameSanitizer::sanitize($input, DocumentType::Pdf));
    }

    public function test_falls_back_when_nothing_is_left(): void
    {
        foreach (['', '..', '/', '../', "\x00\x01", '   ', '...'] as $input) {
            $this->assertSame('document.pdf', OriginalNameSanitizer::sanitize($input, DocumentType::Pdf), var_export($input, true));
        }

        $this->assertSame('document.docx', OriginalNameSanitizer::sanitize('', DocumentType::Docx));
    }

    public function test_invalid_utf8_does_not_break_it(): void
    {
        $name = OriginalNameSanitizer::sanitize("bad\xff\xfe name.pdf", DocumentType::Pdf);

        $this->assertTrue(mb_check_encoding($name, 'UTF-8'));
        $this->assertStringEndsWith('name.pdf', $name);
    }

    public function test_long_names_are_limited_but_keep_the_extension(): void
    {
        $name = OriginalNameSanitizer::sanitize(str_repeat('ж', 400).'.docx', DocumentType::Docx);

        $this->assertSame(OriginalNameSanitizer::MAX_LENGTH, mb_strlen($name));
        $this->assertStringEndsWith('.docx', $name);
    }

    public function test_a_name_at_the_limit_is_untouched(): void
    {
        $name = str_repeat('a', OriginalNameSanitizer::MAX_LENGTH - 4).'.pdf';

        $this->assertSame($name, OriginalNameSanitizer::sanitize($name, DocumentType::Pdf));
    }
}
