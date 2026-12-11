<?php

namespace Tests\Unit\Outbox;

use App\Services\Outbox\OutboxBackoff;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class OutboxBackoffTest extends TestCase
{
    /** @return array<string, array{int, int}> */
    public static function delays(): array
    {
        return [
            'first failure' => [1, 5],
            'second' => [2, 10],
            'third' => [3, 20],
            'sixth' => [6, 160],
            'capped' => [7, 300],
            'stays capped' => [50, 300],
            'huge attempt count does not overflow' => [PHP_INT_MAX, 300],
            'zero is treated as the first' => [0, 5],
        ];
    }

    #[DataProvider('delays')]
    public function test_capped_exponential_delay(int $attempts, int $expected): void
    {
        $this->assertSame($expected, OutboxBackoff::seconds($attempts));
    }
}
