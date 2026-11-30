<?php

namespace EasyCo\Shipments\Tests;

use PHPUnit\Framework\TestCase;

/** CLAUDE.md rule 5: every explicit identifier the three migrations name fits MySQL's 64 characters (checked from the source, on any driver). */
final class MigrationIdentifiersTest extends TestCase
{
    public function test_every_named_index_constraint_and_table_is_at_most_64_characters(): void
    {
        $files = glob(__DIR__.'/../database/migrations/*.php');
        $this->assertCount(3, $files);

        $names = [];

        foreach ($files as $file) {
            $source = (string) file_get_contents($file);

            // 'shp_x_uq' style names given to unique(), index(), foreign() and CHECK constraints, and the TABLE constants
            preg_match_all("/'((?:shp|shpp|shpe)_[a-z_]+)'/", $source, $explicit);
            preg_match_all("/CONSTRAINT ('?)([a-z_]+)\\1|const TABLE = '([a-z_]+)'/", $source, $others);
            $names = [...$names, ...$explicit[1], ...array_filter($others[2]), ...array_filter($others[3])];
        }

        $names = array_unique($names);
        $this->assertContains('shp_one_live_uq', $names);
        $this->assertContains('shpe_dedupe_uq', $names);
        $this->assertContains('shpp_seq_uq', $names);
        $this->assertGreaterThan(15, count($names));

        foreach ($names as $name) {
            $this->assertLessThanOrEqual(64, strlen($name), $name.' is longer than 64 characters');
        }
    }
}
