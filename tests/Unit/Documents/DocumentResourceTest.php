<?php

namespace Tests\Unit\Documents;

use App\Enums\DocumentType;
use App\Http\Resources\DocumentResource;
use App\Models\Document;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DocumentResourceTest extends TestCase
{
    private function document(int $size = 1234, string $expires = '2026-12-12 10:00:00'): Document
    {
        return (new Document)->forceFill([
            'id' => '01kc0000000000000000000doc',
            'original_name' => 'a.pdf',
            'extension' => DocumentType::Pdf,
            'mime_type' => 'application/pdf',
            'size_bytes' => $size,
            'uploaded_at' => CarbonImmutable::parse('2026-12-11 10:00:00.250000', 'UTC'),
            'expires_at' => CarbonImmutable::parse($expires, 'UTC'),
        ]);
    }

    public function test_has_exactly_the_contract_fields(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00', 'UTC'));

        $data = (new DocumentResource($this->document()))->toArray(new Request);

        $this->assertSame([
            'id' => '01kc0000000000000000000doc',
            'original_name' => 'a.pdf',
            'extension' => 'pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => 1234,
            'size_human' => '1.2 KB',
            'uploaded_at' => '2026-12-11T10:00:00.250000Z',
            'expires_at' => '2026-12-12T10:00:00.000000Z',
            'expires_in_seconds' => 86400,
        ], $data);
    }

    public function test_expires_in_seconds_never_goes_negative(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-13 00:00:00', 'UTC'));

        $data = (new DocumentResource($this->document()))->toArray(new Request);

        $this->assertSame(0, $data['expires_in_seconds']);
    }

    /**
     * @return array<string, array{int, string}>
     */
    public static function sizes(): array
    {
        return [
            'zero' => [0, '0 B'],
            'bytes' => [512, '512 B'],
            'rounds up near a kilobyte' => [999, '1 KB'],
            'one kb' => [1024, '1 KB'],
            'fractional kb' => [1536, '1.5 KB'],
            'megabytes' => [5 * 1024 * 1024, '5 MB'],
            'the default limit' => [10 * 1024 * 1024, '10 MB'],
        ];
    }

    #[DataProvider('sizes')]
    public function test_human_size(int $bytes, string $expected): void
    {
        $data = (new DocumentResource($this->document($bytes)))->toArray(new Request);

        $this->assertSame($expected, $data['size_human']);
    }
}
