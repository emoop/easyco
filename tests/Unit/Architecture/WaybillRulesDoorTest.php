<?php

namespace Tests\Unit\Architecture;

use App\Couriers\CourierDirectory;
use Tests\TestCase;

/**
 * COUR-4c (validation-architecture.md §3.2): a courier's waybill mode decides only whether a NEW waybill may be created, and `App\Couriers\WaybillRules` is the only
 * class that asks about a waybill (the courier settings page asks only to show the choice). A second reader of `waybillMode()`, or of the stored option, is how an existing waybill once lost its print and cancel buttons.
 */
class WaybillRulesDoorTest extends TestCase
{
    use ValueDoorSources;

    /** `waybillMode(` called (not declared), and the option named to read it: its constant, or a settings key ending in `.waybills`. */
    private const CALL = '/(?:->|::)\s*waybillMode\s*\(/';

    private const OPTION = '/CourierOption::WAYBILLS(?![A-Z_])|[\'"]couriers\.[^\'"]*\.waybills[\'"]/';

    public function test_only_waybill_rules_asks_for_the_waybill_mode(): void
    {
        $this->assertSame([
            'app/Couriers/WaybillRules.php' => 1,
            // the merchant's settings page: shows the choice as it behaves (effectiveOption); it decides nothing about a waybill
            'app/Filament/Pages/Settings/CouriersSettings.php' => 1,
        ], $this->doorHits(fn (string $source): array => $this->hits(self::CALL, $source)));
    }

    public function test_the_option_is_read_only_by_the_directory_and_the_settings_page(): void
    {
        $found = array_keys($this->doorHits(fn (string $source): array => $this->hits(self::OPTION, $source)));

        $this->assertSame([
            'app/Couriers/CourierDirectory.php',
            // the merchant's own form: shows the stored choice and hides one-click where there is no gateway
            'app/Filament/Pages/Settings/CouriersSettings.php',
        ], $found);
    }

    public function test_the_scanner_finds_what_it_must_and_nothing_else(): void
    {
        $this->assertCount(2, $this->hits(self::CALL, '$a->waybillMode($c); CourierDirectory::waybillMode("x");'));
        $this->assertSame([], $this->hits(self::CALL, 'public function waybillMode(string $code): string'));
        $this->assertCount(2, $this->hits(self::OPTION, "\$d->option(\$c, CourierOption::WAYBILLS); get('couriers.boxnow.waybills');"));
        $this->assertSame([], $this->hits(self::OPTION, 'CourierOption::WAYBILLS_ONE_CLICK; CourierOption::WAYBILLS_MANUAL;'));
        $this->assertTrue(method_exists(CourierDirectory::class, 'waybillMode'), 'the method the scan looks for still has this name');
    }

    /** @return list<array{line: int, what: string}> */
    private function hits(string $pattern, string $source): array
    {
        preg_match_all($pattern, $source, $matches, PREG_OFFSET_CAPTURE);

        return array_map(static fn (array $m): array => ['line' => substr_count(substr($source, 0, $m[1]), "\n") + 1, 'what' => $m[0]], $matches[0]);
    }
}
