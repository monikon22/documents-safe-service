<?php

namespace Tests\Unit\Documents;

use App\Enums\DeletionReason;
use App\Enums\DocumentType;
use App\Models\Document;
use App\Services\Documents\DeletionEventPayload;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class DeletionEventPayloadTest extends TestCase
{
    public function test_builds_payload_v1(): void
    {
        $document = (new Document)->forceFill([
            'id' => '01kc0000000000000000000doc',
            'original_name' => 'report.pdf',
            'extension' => DocumentType::Pdf,
            'size_bytes' => 12345,
            'uploaded_at' => CarbonImmutable::parse('2026-12-11 10:00:00.5', 'UTC'),
        ]);

        $payload = DeletionEventPayload::make(
            '01kc0000000000000000000evt',
            $document,
            DeletionReason::Expired,
            CarbonImmutable::parse('2026-12-11 11:00:00.123456', 'UTC'),
        );

        $this->assertSame([
            'schema' => 'document.deleted.v1',
            'event_id' => '01kc0000000000000000000evt',
            'document_id' => '01kc0000000000000000000doc',
            'original_name' => 'report.pdf',
            'extension' => 'pdf',
            'size_bytes' => 12345,
            'reason' => 'expired',
            'uploaded_at' => '2026-12-11T10:00:00.500000Z',
            'deleted_at' => '2026-12-11T11:00:00.123456Z',
        ], $payload);
    }

    public function test_reasons_have_stable_values(): void
    {
        $this->assertSame('manual', DeletionReason::Manual->value);
        $this->assertSame('expired', DeletionReason::Expired->value);
        $this->assertCount(2, DeletionReason::cases());
    }
}
