<?php

namespace Tests\Feature\Shipments;

use EasyCo\Shipments\Persistence\Eloquent\UniqueViolation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * COUR-3a.2 on the project's test database (MySQL / MariaDB, locally and in CI): the shared storage contract, plus what only the server enforces
 * (the CHECKs, the generated column, the identifier lengths).
 */
class ShipmentPersistenceTest extends TestCase
{
    use RefreshDatabase;
    use ShipmentStorageContract;

    protected function setUp(): void
    {
        parent::setUp();

        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('The server-side CHECKs and the generated column are read back on MySQL / MariaDB only.');
        }
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function badRows(): array
    {
        return [
            'an unknown state' => [['state' => 'exploded']],
            'a state in capitals' => [['state' => 'CREATED']],
            'a negative cod' => [['cod_minor' => -1]],
            'a negative declared value' => [['declared_value_minor' => -1]],
            'a negative weight' => [['weight_grams' => -1]],
            'attempt 0' => [['attempt' => 0]],
            'an unknown destination kind' => [['destination_kind' => 'moon']],
            'an unknown payer' => [['payer' => 'nobody']],
        ];
    }

    /** @param array<string, mixed> $override */
    #[DataProvider('badRows')]
    public function test_the_check_constraints_reject_a_bad_row(array $override): void
    {
        $e = $this->violationOf(fn () => DB::table('shipments')->insert($this->rawShipment($override)));

        $this->assertSame(0, DB::table('shipments')->count());
        $this->assertFalse(UniqueViolation::is($e), 'a CHECK failure is not read as a unique collision');
        $this->assertSame(3819, (int) $e->errorInfo[1], 'MySQL: ER_CHECK_CONSTRAINT_VIOLATED');
    }

    public function test_zero_amounts_and_null_amounts_are_accepted(): void
    {
        DB::table('shipments')->insert($this->rawShipment(['cod_minor' => 0, 'declared_value_minor' => 0, 'weight_grams' => 0]));
        DB::table('shipments')->insert($this->rawShipment(['order_id' => 'raw-2', 'reference' => 'raw-2#1', 'cod_minor' => null, 'declared_value_minor' => null]));

        $this->assertSame(2, DB::table('shipments')->count());
    }

    public function test_the_parcel_and_event_checks_reject_bad_values(): void
    {
        $shipment = $this->stored('ord-1', 1);
        $id = $shipment->id();

        $this->violationOf(fn () => DB::table('shipment_parcels')->insert(['shipment_id' => $id, 'seq' => 9, 'weight_grams' => -5]));
        $this->violationOf(fn () => DB::table('shipment_events')->insert(['shipment_id' => $id, 'source' => 'carrier_pigeon', 'transition' => 'created', 'occurred_at' => '2026-11-30 10:00:00', 'dedupe_key' => 'a']));
        $this->violationOf(fn () => DB::table('shipment_events')->insert(['shipment_id' => $id, 'source' => 'system', 'transition' => 'teleported', 'occurred_at' => '2026-11-30 10:00:00', 'dedupe_key' => 'b']));
        $this->violationOf(fn () => DB::table('shipment_events')->insert(['shipment_id' => $id, 'source' => 'system', 'transition' => 'created', 'occurred_at' => '2026-11-30 10:00:00', 'dedupe_key' => 'c', 'cod_collected_minor' => -1]));

        // the room left for COUR-3b: a webhook / poll row is accepted already
        DB::table('shipment_events')->insert(['shipment_id' => $id, 'source' => 'webhook', 'transition' => 'created', 'occurred_at' => '2026-11-30 10:00:00', 'dedupe_key' => 'd']);
        DB::table('shipment_events')->insert(['shipment_id' => $id, 'source' => 'poll', 'transition' => 'created', 'occurred_at' => '2026-11-30 10:00:00', 'dedupe_key' => 'e']);

        $this->assertSame(2, DB::table('shipment_events')->where('shipment_id', $id)->count());
    }

    public function test_a_shipment_with_history_cannot_be_deleted_and_a_parcel_row_is_unique_per_sequence(): void
    {
        $shipment = $this->stored('ord-1', 1);
        $this->created($shipment);

        $this->violationOf(fn () => DB::table('shipments')->where('id', $shipment->id())->delete());
        $this->assertSame(1, DB::table('shipments')->count(), 'history keeps the shipment (rule 4)');

        $this->assertTrue(UniqueViolation::is($this->violationOf(fn () => DB::table('shipment_parcels')->insert(['shipment_id' => $shipment->id(), 'seq' => 1, 'weight_grams' => 1]))));
    }

    public function test_the_live_key_is_generated_by_the_server_from_the_state_and_the_order(): void
    {
        $shipment = $this->stored('ord-1', 1);
        $this->assertSame('ord-1', DB::table('shipments')->value('live_key'));

        $shipment->markFailed('rejected', $this->now());
        $this->repository()->save($shipment);
        $this->assertNull(DB::table('shipments')->value('live_key'), 'a final shipment has no live key');

        $create = (string) DB::selectOne('SHOW CREATE TABLE shipments')->{'Create Table'};
        $this->assertMatchesRegularExpression('/`live_key` varchar\(40\).* GENERATED ALWAYS AS .*STORED/i', $create);
        $this->assertStringContainsString('UNIQUE KEY `shp_one_live_uq` (`live_key`)', $create);
        $this->assertStringContainsString('UNIQUE KEY `shp_order_attempt_uq` (`order_id`,`attempt`)', $create);
    }

    public function test_every_identifier_of_the_three_tables_is_at_most_64_characters_on_the_server(): void
    {
        $schema = DB::getDatabaseName();
        $tables = ['shipments', 'shipment_parcels', 'shipment_events'];

        $names = [
            ...$tables,
            ...DB::table('information_schema.COLUMNS')->where('TABLE_SCHEMA', $schema)->whereIn('TABLE_NAME', $tables)->pluck('COLUMN_NAME')->all(),
            ...DB::table('information_schema.STATISTICS')->where('TABLE_SCHEMA', $schema)->whereIn('TABLE_NAME', $tables)->pluck('INDEX_NAME')->all(),
            ...DB::table('information_schema.TABLE_CONSTRAINTS')->where('CONSTRAINT_SCHEMA', $schema)->whereIn('TABLE_NAME', $tables)->pluck('CONSTRAINT_NAME')->all(),
        ];

        $this->assertGreaterThan(40, count($names));
        $this->assertContains('shp_one_live_uq', $names);
        $this->assertContains('shpe_dedupe_uq', $names);
        $this->assertContains('shp_state_check', $names);

        foreach ($names as $name) {
            $this->assertLessThanOrEqual(64, strlen((string) $name), $name.' is longer than 64 characters');
        }
    }
}
