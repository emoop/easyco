<?php

namespace Tests\Feature;

use App\Services\PhoneKeyRebuild;
use App\Settings\Contracts\SiteSettingsRepository;
use App\Settings\StoreCountry;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\InsertsCustomerOrders;
use Tests\Concerns\RestoresSchemaWithoutRemigrating;
use Tests\TestCase;

/**
 * VAL-3 part 2: the migration `2026_12_18_000001_rekey_phone_identity_keys` brings `orders.phone_key` and the phone blocks' `order_blocks.value_key` to the ONE key (the E.164 form,
 * or `u:` + nine digits for a value that cannot be read), reading each number in the DELIVERY country of its order; IDEMPOTENT; and changes the CHECK of `phone_key` with it.
 * Only test data: the old state is made with `down()` and rows written for the purpose.
 */
class RekeyPhoneIdentityKeysMigrationTest extends TestCase
{
    use InsertsCustomerOrders;
    use RefreshDatabase;
    use RestoresSchemaWithoutRemigrating;

    private const MIGRATION = 'database/migrations/2026_12_18_000001_rekey_phone_identity_keys.php';

    protected function setUp(): void
    {
        parent::setUp();

        // BEFORE the fixtures below: a DDL commits, and what was written before it is the baseline to restore
        $this->captureDatabaseFingerprint();
        app(SiteSettingsRepository::class)->set(StoreCountry::KEY, 'BG');
    }

    protected function tearDown(): void
    {
        $this->restoreFingerprintedState();
        $this->databaseMatchesFingerprint();
        parent::tearDown();
        $this->skipRemigrationIfClean();
    }

    private function migration(): object
    {
        return require base_path(self::MIGRATION);
    }

    /** @return array<string, int> the ids of the orders by what they are */
    private function oldRows(): array
    {
        $ids = [
            'e164' => $this->insertOrder(['phone' => '+359888123456', 'phone_key' => '888123456']),
            'national_bg' => $this->insertOrder(['phone' => '0888 123 456', 'phone_key' => '888123456']),
            'national_gr' => $this->insertOrder(['phone' => '210 123 4567', 'phone_key' => '101234567']),
            'unreadable' => $this->insertOrder(['phone' => '123456789', 'phone_key' => '123456789']),
            'short' => $this->insertOrder(['phone' => '12345', 'phone_key' => null]),
        ];

        DB::table('orders')->whereIn('id', [$ids['e164'], $ids['national_bg'], $ids['unreadable'], $ids['short']])->update(['country' => 'BG']);
        DB::table('orders')->where('id', $ids['national_gr'])->update(['country' => 'GR']);

        return $ids;
    }

    private function block(string $type, string $key, string $display, ?int $sourceOrder = null): int
    {
        return (int) DB::table('order_blocks')->insertGetId([
            'type' => $type, 'value_key' => $key, 'value_display' => $display, 'source_order_id' => $sourceOrder, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function key(int $order): ?string
    {
        return DB::table('orders')->where('id', $order)->value('phone_key');
    }

    private function blockKey(int $block): string
    {
        return (string) DB::table('order_blocks')->where('id', $block)->value('value_key');
    }

    public function test_mixed_old_rows_are_brought_to_the_one_key_in_their_delivery_country(): void
    {
        $migration = $this->migration();
        $migration->down(); // the shape and the checks of the old key
        $ids = $this->oldRows();

        $fromGreece = $this->block('phone', '101234567', '210 123 4567', $ids['national_gr']);
        $typedByHand = $this->block('phone', '888123456', '0888 123 456');
        $emailBlock = $this->block('email', 'someone@example.com', 'someone@example.com');
        $ipBlock = $this->block('ip', '203.0.113.9', '203.0.113.9');

        $migration->up();

        $this->assertSame('+359888123456', $this->key($ids['e164']));
        $this->assertSame('+359888123456', $this->key($ids['national_bg']), '0888 … and +359 888 … are one key');
        $this->assertSame('+302101234567', $this->key($ids['national_gr']), 'read in the delivery country, not the store\'s');
        $this->assertSame('u:123456789', $this->key($ids['unreadable']), 'a value that cannot be read has its own key type');
        $this->assertNull($this->key($ids['short']));

        $this->assertSame('+302101234567', $this->blockKey($fromGreece), 'a block made from an order reads in that order\'s country');
        $this->assertSame('+359888123456', $this->blockKey($typedByHand), 'a block typed by hand has no country on record: the store\'s');
        $this->assertSame('someone@example.com', $this->blockKey($emailBlock));
        $this->assertSame('203.0.113.9', $this->blockKey($ipBlock));
    }

    public function test_a_second_run_changes_nothing(): void
    {
        $migration = $this->migration();
        $migration->down();
        $ids = $this->oldRows();
        $block = $this->block('phone', '888123456', '0888 123 456');

        $migration->up();

        $keys = array_map(fn (int $id): ?string => $this->key($id), $ids);
        $blockKey = $this->blockKey($block);
        $updated = DB::table('orders')->pluck('updated_at', 'id')->all();

        $this->assertSame(['seen' => 5, 'changed' => 0], PhoneKeyRebuild::orders(), 'nothing left to rewrite');
        $this->assertSame(['seen' => 1, 'changed' => 0], PhoneKeyRebuild::blocks());

        $migration->up();

        $this->assertSame($keys, array_map(fn (int $id): ?string => $this->key($id), $ids));
        $this->assertSame($blockKey, $this->blockKey($block));
        $this->assertSame($updated, DB::table('orders')->pluck('updated_at', 'id')->all(), 'only the key column is ever written, and not when it is right');
    }

    public function test_only_the_key_columns_are_written(): void
    {
        $migration = $this->migration();
        $migration->down();
        $ids = $this->oldRows();
        $before = DB::table('orders')->orderBy('id')->get()->map(fn ($row) => collect((array) $row)->except('phone_key', 'updated_at')->all())->all();

        $migration->up();

        $after = DB::table('orders')->orderBy('id')->get()->map(fn ($row) => collect((array) $row)->except('phone_key', 'updated_at')->all())->all();
        $this->assertSame($before, $after, 'no phone, name, address or status changes');
        $this->assertCount(5, $ids);
    }

    public function test_the_check_follows_the_new_format_and_down_puts_the_old_one_back(): void
    {
        $migration = $this->migration();
        $migration->down();

        $this->assertStringNotContainsString('u:', $this->clause());

        $migration->up();

        $this->assertStringContainsString('u:', $this->clause());

        foreach (['+359888123456', 'u:123456789', null] as $good) {
            $this->assertIsInt($this->insertOrder(['phone' => '+359888123456', 'phone_key' => $good]));
        }

        foreach (['888123456', 'u:12345', '+0123456789', 'abc'] as $bad) {
            try {
                $this->insertOrder(['phone' => '+359888123456', 'phone_key' => $bad]);
                $this->fail("the check let '$bad' through");
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }

        $unreadable = $this->insertOrder(['phone' => '123456789', 'phone_key' => 'u:123456789']);

        $migration->down();

        $this->assertSame('123456789', $this->key($unreadable), 'down: the key of its era, without the prefix');
        $this->assertStringNotContainsString('u:', $this->clause());

        $migration->up();

        $this->assertSame('u:123456789', $this->key($unreadable));
    }

    private function clause(): string
    {
        return (string) DB::table('information_schema.check_constraints')
            ->where('constraint_schema', DB::getDatabaseName())
            ->where('constraint_name', 'ord_phone_key_check')
            ->value('check_clause');
    }
}
