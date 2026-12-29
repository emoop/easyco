<?php

namespace Tests\Unit\Architecture;

use App\Shipments\CollectOnDelivery;
use Tests\TestCase;

/**
 * validation-architecture.md §3.2: the rows behind the amount to collect on delivery are built by `App\Shipments\CollectOnDeliveryRows` only, so that there is one
 * answer to what the money is for, and it adds up to CollectOnDelivery::minor (CollectOnDeliveryRowsTest).
 */
class CollectOnDeliveryRowsDoorTest extends TestCase
{
    use ValueDoorSources;

    private const BUILDS = '/\bnew\s+\\\\?(?:App\\\\Shipments\\\\)?CollectOnDeliveryRow\s*\(/';

    public function test_only_the_door_builds_a_row(): void
    {
        $this->assertSame(['app/Shipments/CollectOnDeliveryRows.php'], array_keys($this->doorHits(fn (string $source): array => $this->hits($source))));
    }

    public function test_the_scanner_finds_a_row_being_built_and_nothing_else(): void
    {
        $this->assertCount(2, $this->hits('new CollectOnDeliveryRow($k, null, 1, 0); new \App\Shipments\CollectOnDeliveryRow(...$a);'));
        $this->assertSame([], $this->hits('new CollectOnDeliveryRows($c, $l); function f(CollectOnDeliveryRow $r) {}'));
        $this->assertTrue(class_exists(CollectOnDelivery::class));
    }

    /** @return list<array{line: int, what: string}> */
    private function hits(string $source): array
    {
        preg_match_all(self::BUILDS, $source, $matches, PREG_OFFSET_CAPTURE);

        return array_map(static fn (array $m): array => ['line' => substr_count(substr($source, 0, $m[1]), "\n") + 1, 'what' => $m[0]], $matches[0]);
    }
}
