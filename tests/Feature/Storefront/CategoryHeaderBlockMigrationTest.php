<?php

namespace Tests\Feature\Storefront;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RestoresSchemaWithoutRemigrating;
use Tests\TestCase;

/** CD-1b: the migration of `catalog_categories.header_block_id` («Блок отгоре»). Real DDL, so the class wears RestoresSchemaWithoutRemigrating like every DDL test of this project. */
class CategoryHeaderBlockMigrationTest extends TestCase
{
    use RefreshDatabase;
    use RestoresSchemaWithoutRemigrating;

    protected function setUp(): void
    {
        parent::setUp();

        $this->captureDatabaseFingerprint();
    }

    protected function tearDown(): void
    {
        $this->restoreFingerprintedState();
        $this->databaseMatchesFingerprint();

        parent::tearDown();

        $this->skipRemigrationIfClean();
    }

    public function test_the_migration_adds_and_drops_the_column(): void
    {
        $migration = require base_path('database/migrations/2026_10_31_000001_add_header_block_id_to_catalog_categories_table.php');

        $this->assertTrue(Schema::hasColumn('catalog_categories', 'header_block_id'));
        $migration->down();
        $this->assertFalse(Schema::hasColumn('catalog_categories', 'header_block_id'));
        $migration->up();
        $this->assertTrue(Schema::hasColumn('catalog_categories', 'header_block_id'));
    }
}
