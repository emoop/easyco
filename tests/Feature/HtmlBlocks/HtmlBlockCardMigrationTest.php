<?php

namespace Tests\Feature\HtmlBlocks;

use App\Content\HtmlBlocks\HtmlBlockModel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RestoresSchemaWithoutRemigrating;
use Tests\TestCase;

/** HB-5: the migration of `html_blocks.kind` / `card`. Real DDL, so the class wears RestoresSchemaWithoutRemigrating like every DDL test of this project. */
class HtmlBlockCardMigrationTest extends TestCase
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

    public function test_the_migration_is_additive_and_reversible(): void
    {
        $migration = require base_path('database/migrations/2026_11_03_000001_add_kind_and_card_to_html_blocks.php');
        $text = HtmlBlockModel::query()->create(['title' => 'Keep', 'body' => '<p>keep me</p>']);

        $migration->down();
        $this->assertFalse(Schema::hasColumn('html_blocks', 'kind'));
        $this->assertFalse(Schema::hasColumn('html_blocks', 'card'));
        $this->assertSame('<p>keep me</p>', DB::table('html_blocks')->where('id', $text->id)->value('body'), 'nothing else is touched');

        $migration->up();
        $migration->up();
        $this->assertTrue(Schema::hasColumn('html_blocks', 'kind') && Schema::hasColumn('html_blocks', 'card'), 'idempotent');
        $this->assertSame('text', DB::table('html_blocks')->where('id', $text->id)->value('kind'), 'an old row is a text block');
    }
}
