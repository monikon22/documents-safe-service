<?php

namespace Tests\Unit\Documents;

use App\Enums\DocumentType;
use App\Services\Documents\DocumentStoragePath;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class DocumentStoragePathTest extends TestCase
{
    public function test_path_is_year_month_id_and_detected_extension(): void
    {
        $at = CarbonImmutable::parse('2026-12-11 23:30:00', 'UTC');

        $this->assertSame(
            'documents/2026/12/01kc0000000000000000000000.pdf',
            DocumentStoragePath::for('01kc0000000000000000000000', DocumentType::Pdf, $at),
        );
        $this->assertSame(
            'documents/2026/12/01kc0000000000000000000000.docx',
            DocumentStoragePath::for('01kc0000000000000000000000', DocumentType::Docx, $at),
        );
    }

    public function test_the_month_is_taken_in_utc(): void
    {
        $at = CarbonImmutable::parse('2026-12-31 23:30:00-05:00');

        $this->assertStringStartsWith('documents/2027/01/', DocumentStoragePath::for('x', DocumentType::Pdf, $at));
    }
}
