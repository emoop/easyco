<?php

namespace Tests\Unit\Architecture;

use App\Support\Scan\PackageSourceScanner;
use PHPUnit\Framework\TestCase;

/**
 * ARCH-1: a package's tables are written through the package. This test freezes today's state: every direct write to a table a package owns, outside that package's
 * `src/Persistence/` folder, is pinned below (file => count and a reason); a new one fails here until somebody looks at it and adds it on purpose.
 *
 * The package tables are DERIVED (every `Schema::create` of a migration under packages/EasyCo/ * /database/migrations); their number is pinned, so a new table is noticed. Read off the
 * tokenizer, in app/, routes/, database/seeders, database/factories and packages/EasyCo/ * /src (the migrations themselves are not scanned):
 *  - `DB::table('<package table>')` followed in the chain by a write (insert / insertOrIgnore / insertGetId / update / updateOrInsert / upsert / delete / truncate / increment / decrement);
 *  - `DB::statement / update / insert / delete / unprepared` whose SQL names a package table;
 *  - a static write on a package model (`Model::create`, `Model::where(…)->update`, `Model::query()->delete` …);
 *  - an instance write on a variable the tokenizer can tell holds a package model: typed (parameter, property, `@var`), made by `new` / a static chain / a method of the same file that
 *    returns one, a `foreach` or an `each()` over such a chain (`->save()`, `->update(`, `->delete()`, `->forceDelete()`, `->forceFill(…)->save()`, a relation's `->create(`).
 * What it cannot tell: a model or builder that comes out of ANOTHER class's method or a repository, a table named by a variable (reported as `unresolved`: pinned like a hit), a write through
 * a join onto a package table from a builder on another table, a closure whose model parameter is untyped and not the first of an `each` / `chunk` / `map`.
 * App-owned tables (site_settings, mail_log, order_events, pages, menus …) are not in scope.
 */
class RawTableWriteTest extends TestCase
{
    /** The number of package tables. A table added to (or removed from) a package migration fails here: look at it, then change the number. */
    private const PACKAGE_TABLE_COUNT = 63; // PAY-3: + payment_sessions, written only by EloquentPaymentSessionRepository

    /** The number of package models (Eloquent classes of a package's Persistence folder) the scanner knows by name. */
    private const PACKAGE_MODEL_COUNT = 49; // PAY-3: + PaymentSessionModel

    /**
     * file => [number of direct writes found there, why it is there and the task that removes it]. The writes of a package's own Persistence folder are not listed: they are the door.
     * «sanctioned» = a deletion or anonymisation the design documents allow (CLAUDE.md rule 4, catalog-domain-design.md §3.19).
     */
    private const PINNED = [
        // ---- orders and the rows around them
        'app/Console/Commands/RebuildOrderIdentityKeys.php' => [1, 'orders: direct update of the four identity-key columns by a rebuild command, to move behind the Order aggregate — VAL-4'],
        'app/Services/OrderPlacementSnapshotWriter.php' => [1, 'order_placement_snapshots: the snapshot row is created through its model by an app-layer writer, to move behind the Order package — VAL-4'],
        'app/Privacy/OrderAnonymiser.php' => [4, 'personal fields of the order snapshot, payments, refunds and receipts after the retention period — sanctioned, rule 4 (ACC-4b)'],
        'app/Services/PhoneBackfill.php' => [1, 'phone columns of orders and addresses, one-off backfill; the table is named by a variable — VAL-4'],
        'app/Services/PhoneKeyRebuild.php' => [1, 'orders: direct update of phone_key only, by the rekey migration and the rebuild command (one key for a phone, VAL-3), to move behind the Order aggregate — VAL-4'],
        // ---- account tables
        'app/Console/Commands/PruneAccountResetTokens.php' => [1, 'account tables: direct delete of expired reset tokens, to move behind Account — SEC-5e'],
        'app/Console/Commands/PruneUnverifiedAccounts.php' => [1, 'account tables: direct delete of unverified accounts, to move behind Account — SEC-5e'],
        'app/Http/Controllers/Api/AccountApi.php' => [1, 'account tables: direct write of a reset token, to move behind Account — SEC-5e'],
        'app/Http/Controllers/Api/AccountEmailController.php' => [4, 'account tables: direct write of the pending email change (the account row itself is written by Account, SEC-ACC), to move behind Account — SEC-5e'],
        'app/Http/Controllers/Api/AccountPasswordController.php' => [1, 'account tables: direct delete of the reset token (the password itself is written by Account, SEC-ACC), to move behind Account — SEC-5e'],
        'app/Http/Controllers/Api/AccountVerificationController.php' => [1, 'account tables: direct update of the verification time, to move behind Account — SEC-5e'],
        'app/Privacy/PrivacyEraser.php' => [3, 'account tables: erasure of an account and its token rows, to move behind Account — SEC-5e'],
        'packages/EasyCo/Account/src/Security/AccountSessionVersion.php' => [1, 'account tables: direct update of the session version and remember token, to move into Account\'s Persistence — SEC-5e'],
        // ---- catalog and media
        'app/Services/CatalogDeletion.php' => [6, 'configuration rows (price list items and scopes, costs, promotion scopes, cart lines) go with the variation or product — sanctioned, rule 4 (catalog-domain-design.md §3.19); the stock rows go through Inventory (VAL-4d.2)'],
        'app/Console/Commands/PruneProductsToOriginal.php' => [6, 'dev-only prune command: deletes catalog and configuration rows outside the sanctioned deletion operation (its stock rows go through Inventory, VAL-4d.2) — one-off command, candidate for removal'],
        'app/Services/PriceSort/ProductSortPriceRefresher.php' => [1, 'catalog_products: bulk update of price_from_minor and is_available for the sort price — VAL-4'],
        'app/Console/Commands/BackfillMediaMeta.php' => [1, 'catalog_media: one-off backfill of the details columns (media:backfill-meta) — one-off command, candidate for removal'],
        // ---- addresses and shipping
        'app/Couriers/Settlements/SettlementBuilder.php' => [2, 'shipping_settlements: written by the courier settlement sync of the app layer — VAL-2'],
        'app/Couriers/Settlements/SettlementLinker.php' => [2, 'shipping_pickup_points and shipping_settlements: the link between points and settlements, written by the courier sync — VAL-2'],
    ];

    /** @var list<string>|null */
    private static ?array $tables = null;

    /** @var array<string, string>|null */
    private static ?array $models = null;

    // ---- the derived tables and models ------------------------------------------------------------------------------------------------

    public function test_the_package_tables_are_the_derived_ones(): void
    {
        $tables = $this->tables();

        $this->assertSame(self::PACKAGE_TABLE_COUNT, count($tables), 'a package migration creates a table that was not there (or no longer creates one): add the table to the count here after looking at who may write it. Tables: '.implode(', ', $tables));
        $this->assertContains('orders', $tables);
        $this->assertContains('stock_levels', $tables);
        $this->assertNotContains('site_settings', $tables, 'an app-owned table is not a package table');
    }

    public function test_every_package_model_maps_a_derived_table(): void
    {
        $models = $this->models();

        $this->assertSame(self::PACKAGE_MODEL_COUNT, count($models), 'a package model was added or removed under packages/EasyCo/*/src/Persistence/Eloquent: update the count after checking its table is derived');

        foreach ($models as $class => $table) {
            $this->assertContains($table, $this->tables(), $class.' maps a table no package migration creates');
        }
    }

    // ---- the pinned list ----------------------------------------------------------------------------------------------------------------

    public function test_the_direct_writes_are_the_pinned_ones(): void
    {
        $found = [];
        $lines = [];

        foreach (PackageSourceScanner::sources(dirname(__DIR__, 3), ['app', 'routes', 'database/seeders', 'database/factories', 'packages/EasyCo/*/src']) as $path => $source) {
            if (PackageSourceScanner::isPersistence($path)) {
                continue;
            }

            $writes = PackageSourceScanner::writes($source, $this->tables(), $this->models());

            if ($writes !== []) {
                $found[$path] = count($writes);
                $lines[$path] = implode('; ', array_map(static fn (array $w): string => $w['line'].' '.$w['kind'].' '.$w['subject'].'->'.$w['call'], $writes));
            }
        }

        $pinned = array_map(static fn (array $entry): int => $entry[0], self::PINNED);
        ksort($pinned);
        ksort($found);

        $this->assertSame($pinned, $found, 'a direct write to a package table was added or removed outside the package\'s Persistence folder. Go through the package (its aggregate and repository), or pin the new site in PINNED with its reason and the task that removes it. Found: '.json_encode($lines, JSON_UNESCAPED_SLASHES));
    }

    /**
     * VAL-4d.2: the category header block is the aggregate's now, the stock rows of a deletion go through Inventory's repository, and the address-book command is deleted. None of the
     * three is pinned any more, and the scanner still finds a put-back write (the first test fails for it, and so does this one).
     */
    public function test_the_catalog_stock_and_address_writes_removed_in_val_4d2_stay_removed(): void
    {
        foreach ([
            'app/Filament/Resources/CategoryResource/Pages/CreateCategory.php',
            'app/Filament/Resources/CategoryResource/Pages/EditCategory.php',
            'app/Console/Commands/CleanAddressBook.php',
        ] as $file) {
            $this->assertArrayNotHasKey($file, self::PINNED, $file.': do not pin a raw write again');
        }

        $this->assertFileDoesNotExist(dirname(__DIR__, 3).'/app/Console/Commands/CleanAddressBook.php');

        // what is left in the two deletion files is the sanctioned configuration rows only: no write on stock_levels (a table name or its model)
        foreach (['app/Services/CatalogDeletion.php', 'app/Console/Commands/PruneProductsToOriginal.php'] as $file) {
            foreach (PackageSourceScanner::writes((string) file_get_contents(dirname(__DIR__, 3).'/'.$file), $this->tables(), $this->models()) as $write) {
                $this->assertNotSame('stock_levels', $write['subject'], $file.' writes stock_levels directly again (line '.$write['line'].')');
                $this->assertStringNotContainsString('StockLevel', $write['subject'], $file.' writes stock directly again (line '.$write['line'].')');
            }
        }

        $putBack = [
            '<?php use Illuminate\\Support\\Facades\\DB; class A { public function a($id) { DB::table(\'catalog_categories\')->where(\'id\', $id)->update([\'header_block_id\' => 1]); } }',
            '<?php use Illuminate\\Support\\Facades\\DB; class B { public function a($ids) { DB::table(\'stock_levels\')->whereIn(\'variation_id\', $ids)->delete(); } }',
            '<?php use EasyCo\\Inventory\\Persistence\\Eloquent\\StockLevelModel; class C { public function a($ids) { StockLevelModel::whereIn(\'variation_id\', $ids)->delete(); } }',
        ];

        foreach ($putBack as $source) {
            $this->assertCount(1, PackageSourceScanner::writes($source, $this->tables(), $this->models()), 'the scanner sees the put-back write');
        }
    }

    /**
     * VAL-4d: these three order writes now go through the Order aggregate (Order::recordTracking(), attachToAccount(), markShippingPriceManual()) and the OrderRepository. They are
     * no longer pinned, and the scanner still finds the same write if somebody puts one back: the first test above then fails for the file, and so does this one.
     */
    public function test_the_order_writes_removed_in_val_4d_stay_removed(): void
    {
        foreach (['app/Services/DeliveryChange/OrderDeliveryChanger.php', 'app/Services/GuestOrderAttacher.php', 'app/Services/OrderTrackingRecorder.php'] as $file) {
            $this->assertArrayNotHasKey($file, self::PINNED, $file.' writes `orders` through the aggregate: do not pin a raw write again');

            $writes = PackageSourceScanner::writes((string) file_get_contents(dirname(__DIR__, 3).'/'.$file), $this->tables(), $this->models());
            $this->assertSame([], $writes, $file.' writes a package table directly again');
        }

        $putBack = <<<'PHP'
            <?php
            use Illuminate\Support\Facades\DB;
            class GuestOrderAttacher
            {
                public function attach(int $accountId, array $ids): int
                {
                    return DB::table('orders')->whereIn('id', $ids)->whereNull('account_id')->update(['account_id' => $accountId]);
                }

                public function track(string $orderId): void
                {
                    DB::table('orders')->where('id', $orderId)->update(['tracking_number' => 'X']);
                    DB::table('orders')->where('id', $orderId)->update(['shipping_price_is_manual' => true]);
                }
            }
            PHP;

        $this->assertCount(3, PackageSourceScanner::writes($putBack, $this->tables(), $this->models()), 'the scanner must see each of the three writes that were removed');
    }

    public function test_every_pinned_entry_has_a_count_and_a_reason(): void
    {
        foreach (self::PINNED as $file => [$count, $reason]) {
            $this->assertGreaterThan(0, $count, $file);
            $this->assertGreaterThan(20, strlen($reason), $file.' needs a one-line reason');
            $this->assertFileExists(dirname(__DIR__, 3).'/'.$file, 'a pinned file that no longer exists: remove its entry');
        }
    }

    // ---- the scanner itself -------------------------------------------------------------------------------------------------------------

    public function test_the_scanner_finds_each_kind_of_write(): void
    {
        $sample = <<<'PHP'
            <?php
            namespace App\Sample;

            use EasyCo\Order\Persistence\Eloquent\OrderModel;
            use EasyCo\Order\Persistence\Eloquent\OrderModel as Row;
            use Illuminate\Support\Facades\DB;

            class Sample extends Base
            {
                private const TABLE = 'orders';

                public function __construct(private readonly OrderModel $model) {}

                public function table(): void
                {
                    DB::table('orders')->where('id', 1)->update(['x' => 1]);
                    DB::table('orders as o')->insert(['x' => 1]);
                    \DB::table('stock_levels')->where('id', 1)->increment('quantity');
                    DB::table(self::TABLE)->truncate();
                    DB::transaction(fn () => DB::table('orders')->where('id', 1)->delete());
                    $query = DB::table('orders')->where('id', 1);
                    $query->update(['x' => 2]);
                }

                public function raw(): void
                {
                    DB::statement('UPDATE orders SET x = 1');
                    DB::unprepared("DELETE FROM stock_levels");
                    $sql = <<<SQL
                        INSERT INTO orders (id) VALUES (1)
                        SQL;
                    DB::insert($sql);
                    DB::connection()->statement('REPLACE INTO orders (id) VALUES (1)');
                }

                public function staticWrites(): void
                {
                    OrderModel::create(['x' => 1]);
                    Row::where('id', 1)->update(['x' => 1]);
                    OrderModel::query()->whereKey(1)->delete();
                    OrderModel::firstOrCreate(['id' => 1]);
                    $order = OrderModel::find(1);
                    $order->forceFill(['x' => 1])->save();
                    $order->lines()->create(['x' => 1]);
                }

                public function instanceWrites(OrderModel $typed): void
                {
                    $typed->update(['x' => 1]);
                    $typed->delete();
                    $this->model->save();
                    foreach (OrderModel::where('x', 1)->get() as $row) {
                        $row->touch();
                    }
                    OrderModel::where('x', 1)->each(function ($row) {
                        $row->forceDelete();
                    });
                    $made = new OrderModel();
                    $made->save();
                    $found = $this->load(1);
                    $found->delete();
                }

                private function load(int $id): ?OrderModel
                {
                    return OrderModel::find($id);
                }

                public function dynamic(string $table): void
                {
                    DB::table($table)->where('id', 1)->update(['x' => 1]);
                    DB::statement($unknownSql);
                }
            }
            PHP;

        $hits = array_map(static fn (array $h): string => $h['kind'].':'.$h['subject'].'->'.$h['call'], PackageSourceScanner::writes($sample, $this->sampleTables(), $this->sampleModels()));

        $this->assertSame([
            'table:orders->update',
            'table:orders->insert',
            'table:stock_levels->increment',
            'table:orders->truncate',
            'table:orders->delete',
            'instance:$query->update',
            'raw:orders->statement',
            'raw:stock_levels->unprepared',
            'raw:orders->insert',
            'raw:orders->statement',
            'static:OrderModel->create',
            'static:OrderModel->update',
            'static:OrderModel->delete',
            'static:OrderModel->firstOrCreate',
            'instance:$order->save',
            'instance:$order->create',
            'instance:$typed->update',
            'instance:$typed->delete',
            'instance:$this->model->save',
            'instance:$row->touch',
            'instance:$row->forceDelete',
            'instance:$made->save',
            'instance:$found->delete',
            'unresolved:table(<dynamic>)->update',
            'unresolved:sql(<dynamic>)->statement',
        ], $hits);
    }

    public function test_the_scanner_does_not_flag_what_is_not_a_direct_write(): void
    {
        $sample = <<<'PHP'
            <?php
            namespace App\Sample;

            use EasyCo\Order\Persistence\Eloquent\OrderModel;
            use App\Models\PageModel;
            use Illuminate\Support\Facades\DB;
            use Illuminate\Support\Facades\Schema;

            class Sample
            {
                public function reads(OrderModel $typed, $untyped): void
                {
                    // DB::table('orders')->where('id', 1)->update(['x' => 1]);
                    /* OrderModel::create(['x' => 1]); */
                    $text = "DB::table('orders')->update(); UPDATE orders SET x = 1";
                    $other = 'OrderModel::where(1)->delete()';
                    DB::table('site_settings')->where('id', 1)->update(['x' => 1]);
                    DB::table('mail_log')->insert(['x' => 1]);
                    DB::table('order_events')->delete();
                    PageModel::create(['x' => 1]);
                    DB::table('orders')->where('id', 1)->get();
                    DB::table('orders')->where('id', 1)->first();
                    DB::table('orders')->count();
                    DB::table('stock_levels')->where('id', 1)->sum('quantity');
                    OrderModel::where('id', 1)->first();
                    OrderModel::query()->with('lines')->get();
                    OrderModel::class;
                    OrderModel::TABLE;
                    DB::select('select * from orders where id = ?', [1]);
                    DB::statement('SET FOREIGN_KEY_CHECKS=0');
                    DB::statement('UPDATE site_settings SET x = 1');
                    Schema::table('orders', function ($table) { $table->index('x'); });
                    $untyped->save();
                    $untyped->update(['x' => 1]);
                    $typed->toArray();
                    $typed->refresh();
                    $typed->load('lines');
                    $query = DB::table('mail_log');
                    $query->update(['x' => 1]);
                    $rows = OrderModel::where('x', 1)->get();
                    $rows->count();
                    DB::table('orders')->where('id', 1)->update(['x' => 1]) === 1;
                }
            }
            PHP;

        // the one write is the last statement (a write used in a comparison); everything before it is a comment, a string, an app-owned table, a read or a variable of unknown type
        $hits = PackageSourceScanner::writes($sample, $this->sampleTables(), $this->sampleModels());

        $this->assertSame(['table:orders->update'], array_map(static fn (array $h): string => $h['kind'].':'.$h['subject'].'->'.$h['call'], $hits));
    }

    public function test_a_write_inside_a_packages_persistence_folder_is_the_door_not_a_hit(): void
    {
        $this->assertTrue(PackageSourceScanner::isPersistence('packages/EasyCo/Order/src/Persistence/Eloquent/EloquentOrderRepository.php'));
        $this->assertTrue(PackageSourceScanner::isPersistence('packages/EasyCo/Staff/src/Persistence/X.php'));
        $this->assertFalse(PackageSourceScanner::isPersistence('packages/EasyCo/Account/src/Security/AccountSessionVersion.php'), 'a package\'s other folders are not the door');
        $this->assertFalse(PackageSourceScanner::isPersistence('app/Privacy/Persistence/CustomerNoteModel.php'), 'the app layer has no door to a package\'s tables');
        $this->assertFalse(PackageSourceScanner::isPersistence('app/Settings/Persistence/Eloquent/SiteSettingModel.php'));
    }

    public function test_the_scanner_reads_a_class_that_extends_a_package_model_and_a_docblock_type(): void
    {
        $sample = <<<'PHP'
            <?php
            namespace App\Sample;

            use EasyCo\Staff\Persistence\Eloquent\StaffModel;
            use EasyCo\Order\Persistence\Eloquent\OrderModel;

            class PanelUser extends StaffModel
            {
                /** @var OrderModel */
                private $order;

                public function bump(): void
                {
                    $this->save();
                    static::query()->update(['x' => 1]);
                    /** @var OrderModel $row */
                    $row = $this->something();
                    $row->delete();
                    $this->order->update(['x' => 1]);
                }
            }
            PHP;

        $models = ['EasyCo\\Staff\\Persistence\\Eloquent\\StaffModel' => 'staff', 'EasyCo\\Order\\Persistence\\Eloquent\\OrderModel' => 'orders'];
        $hits = array_map(static fn (array $h): string => $h['kind'].':'.$h['subject'].'->'.$h['call'], PackageSourceScanner::writes($sample, ['staff', 'orders'], $models));

        $this->assertSame(['instance:$this->save', 'static:StaffModel->update', 'instance:$row->delete', 'instance:$this->order->update'], $hits);

        // a class that extends something else is not a model
        $plain = str_replace('extends StaffModel', 'extends \\stdClass', $sample);
        $this->assertSame(['instance:$row->delete', 'instance:$this->order->update'], array_map(static fn (array $h): string => $h['kind'].':'.$h['subject'].'->'.$h['call'], PackageSourceScanner::writes($plain, ['staff', 'orders'], $models)));
    }

    // ---- helpers -------------------------------------------------------------------------------------------------------------------------

    /** @return list<string> */
    private function tables(): array
    {
        return self::$tables ??= PackageSourceScanner::tables(dirname(__DIR__, 3));
    }

    /** @return array<string, string> */
    private function models(): array
    {
        return self::$models ??= PackageSourceScanner::models(dirname(__DIR__, 3));
    }

    /** @return list<string> */
    private function sampleTables(): array
    {
        return ['orders', 'stock_levels'];
    }

    /** @return array<string, string> */
    private function sampleModels(): array
    {
        return ['EasyCo\\Order\\Persistence\\Eloquent\\OrderModel' => 'orders'];
    }
}
