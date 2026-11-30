<?php

namespace Tests\Feature\Shipments;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * COUR-3a.2 on SQLite (3.31+ for the stored generated column): the three shipments migrations are run on a private in-memory connection and the
 * SAME storage contract as on MySQL is asserted there. The project's own test database is not touched (the connection is swapped back in tearDown).
 *
 * The CHECK constraints are MySQL / MariaDB only (the supportsCheck() pattern of the other packages): on SQLite the unique keys and the generated
 * `live_key` are what guard the data, and that is what is proven here.
 */
class ShipmentSqliteTest extends TestCase
{
    use ShipmentStorageContract;

    private string $previousDefault;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.shipments_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]]);
        $this->previousDefault = DB::getDefaultConnection();
        DB::setDefaultConnection('shipments_sqlite');

        foreach (glob(base_path('packages/EasyCo/Shipments/database/migrations/*.php')) as $file) {
            (require $file)->up();
        }
    }

    protected function tearDown(): void
    {
        DB::purge('shipments_sqlite');
        DB::setDefaultConnection($this->previousDefault);

        parent::tearDown();
    }

    public function test_the_connection_under_test_is_sqlite_and_the_live_key_is_a_stored_generated_column(): void
    {
        $this->assertSame('sqlite', DB::getDriverName());

        $this->stored('ord-1', 1);
        $this->assertSame('ord-1', DB::table('shipments')->value('live_key'));

        $sql = (string) DB::selectOne("SELECT sql FROM sqlite_master WHERE name = 'shipments'")->sql;
        $this->assertMatchesRegularExpression('/"live_key" varchar as \(CASE WHEN state IN .* stored/i', $sql);
    }
}
