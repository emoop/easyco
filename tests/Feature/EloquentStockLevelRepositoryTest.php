<?php

namespace Tests\Feature;

use EasyCo\Catalog\Contracts\ProductRepository;
use EasyCo\Catalog\Product;
use EasyCo\Inventory\Contracts\StockLevelRepository;
use EasyCo\Inventory\Exceptions\InsufficientStockException;
use EasyCo\Inventory\Persistence\Eloquent\StockLevelModel;
use EasyCo\Inventory\StockLevel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class EloquentStockLevelRepositoryTest extends TestCase
{
    use RefreshDatabase;

    private static int $productCounter = 0;

    private function repository(): StockLevelRepository
    {
        return app(StockLevelRepository::class);
    }

    private function variationId(): string
    {
        self::$productCounter++;
        $suffix = (string) self::$productCounter;

        $product = Product::createSimple("Product {$suffix}", "SKU-{$suffix}", "product-slug-{$suffix}", createdAt: now()->toDateTimeImmutable());
        app(ProductRepository::class)->save($product);

        return $product->variations()[0]->id();
    }

    public function test_the_real_variation_id_column_has_a_unique_constraint(): void
    {
        // Confirms the actual constraint this repository's upsert
        // behavior depends on — not just trusting the migration file
        // (CLAUDE.md rule 2/project convention).
        $createTable = DB::select('SHOW CREATE TABLE stock_levels')[0]->{'Create Table'};

        $this->assertStringContainsString('UNIQUE KEY `stock_levels_variation_id_unique`', $createTable);
    }

    public function test_find_by_variation_id_for_a_variation_with_no_row_returns_a_real_zero_quantity_object_not_null(): void
    {
        $variationId = $this->variationId();

        $stockLevel = $this->repository()->findByVariationId($variationId);

        $this->assertInstanceOf(StockLevel::class, $stockLevel);
        $this->assertNull($stockLevel->id());
        $this->assertSame($variationId, $stockLevel->variationId());
        $this->assertSame(0, $stockLevel->quantity());
        $this->assertSame(0, StockLevelModel::count());
    }

    public function test_save_creates_a_row_and_assigns_an_id(): void
    {
        $variationId = $this->variationId();
        $stockLevel = StockLevel::forVariation($variationId, 20);

        $this->repository()->save($stockLevel);

        $this->assertNotNull($stockLevel->id());
        $this->assertSame(1, StockLevelModel::count());

        $reloaded = $this->repository()->findByVariationId($variationId);
        $this->assertSame(20, $reloaded->quantity());
    }

    public function test_saving_twice_for_the_same_variation_updates_in_place_never_creates_a_second_row(): void
    {
        $variationId = $this->variationId();

        $this->repository()->save(StockLevel::forVariation($variationId, 10));
        $this->repository()->save(StockLevel::forVariation($variationId, 30));

        $this->assertSame(1, StockLevelModel::count());
        $this->assertSame(30, $this->repository()->findByVariationId($variationId)->quantity());
    }

    public function test_decrease_happy_path_reduces_quantity_correctly(): void
    {
        $variationId = $this->variationId();
        $this->repository()->save(StockLevel::forVariation($variationId, 10));

        $this->repository()->decrease($variationId, 3);

        $this->assertSame(7, $this->repository()->findByVariationId($variationId)->quantity());
    }

    public function test_decrease_requesting_exactly_the_available_amount_succeeds_and_leaves_zero(): void
    {
        $variationId = $this->variationId();
        $this->repository()->save(StockLevel::forVariation($variationId, 5));

        $this->repository()->decrease($variationId, 5);

        $this->assertSame(0, $this->repository()->findByVariationId($variationId)->quantity());
    }

    public function test_decrease_with_insufficient_stock_throws_and_leaves_quantity_unchanged(): void
    {
        $variationId = $this->variationId();
        $this->repository()->save(StockLevel::forVariation($variationId, 3));

        try {
            $this->repository()->decrease($variationId, 4);
            $this->fail('Expected InsufficientStockException was not thrown.');
        } catch (InsufficientStockException $e) {
            // expected
        }

        $this->assertSame(3, $this->repository()->findByVariationId($variationId)->quantity());
    }

    public function test_decrease_against_a_variation_with_no_row_at_all_throws(): void
    {
        $variationId = $this->variationId();

        $this->expectException(InsufficientStockException::class);
        $this->repository()->decrease($variationId, 1);
    }

    public function test_increase_against_a_variation_with_no_row_at_all_creates_one_with_the_increased_amount(): void
    {
        // The exact case decision #7 exists for: increment() alone is
        // a silent no-op against zero matched rows, it does not
        // insert — this test would pass on a bare increment() call in
        // dev but must exercise the real create-then-increment path.
        $variationId = $this->variationId();
        $this->assertSame(0, StockLevelModel::count());

        $this->repository()->increase($variationId, 15);

        $this->assertSame(1, StockLevelModel::count());
        $this->assertSame(15, $this->repository()->findByVariationId($variationId)->quantity());
    }

    public function test_increase_against_an_existing_row_adds_correctly(): void
    {
        $variationId = $this->variationId();
        $this->repository()->save(StockLevel::forVariation($variationId, 10));

        $this->repository()->increase($variationId, 5);

        $this->assertSame(1, StockLevelModel::count());
        $this->assertSame(15, $this->repository()->findByVariationId($variationId)->quantity());
    }

    // ---- VAL-4d.2: deleteForVariations() ------------------------------------------------------------------------------------------

    public function test_delete_for_variations_removes_the_listed_rows_and_only_those(): void
    {
        [$a, $b, $kept] = [$this->variationId(), $this->variationId(), $this->variationId()];
        $noRow = $this->variationId();

        foreach ([$a => 3, $b => 0, $kept => 9] as $id => $quantity) {
            $this->repository()->save(StockLevel::forVariation((string) $id, $quantity));
        }

        $deleted = $this->repository()->deleteForVariations([$a, $b, $noRow, $a]);

        $this->assertSame(2, $deleted, 'the rows that existed, a repeated or row-less id counts nothing');
        $this->assertSame([$kept], StockLevelModel::pluck('variation_id')->map(fn ($id): string => (string) $id)->all());
        $this->assertSame(9, $this->repository()->findByVariationId($kept)->quantity());
    }

    public function test_delete_for_variations_with_no_ids_runs_no_statement(): void
    {
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $this->assertSame(0, $this->repository()->deleteForVariations([]));
        $this->assertSame([], $queries);
    }

    public function test_delete_for_variations_is_chunked_at_500_ids_a_statement(): void
    {
        $deletes = [];
        DB::listen(function ($query) use (&$deletes): void {
            if (str_starts_with($query->sql, 'delete from `stock_levels`')) {
                $deletes[] = substr_count($query->sql, '?');
            }
        });

        // 1,201 ids, none with a row: the statement count is what is measured
        $this->assertSame(0, $this->repository()->deleteForVariations(array_map('strval', range(900001, 901201))));
        $this->assertSame([500, 500, 201], $deletes);
    }

    public function test_the_price_sort_decorator_delegates_a_delete_without_queuing_a_refresh(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $id = $this->variationId();
        $this->repository()->save(StockLevel::forVariation($id, 4));
        \Illuminate\Support\Facades\Queue::fake();   // forget what the save queued

        $this->assertInstanceOf(\App\Services\PriceSort\StockRefreshingRepository::class, $this->repository(), 'the container hands out the decorated repository');
        $this->assertSame(1, $this->repository()->deleteForVariations([$id]));

        $this->assertSame(0, StockLevelModel::count());
        \Illuminate\Support\Facades\Queue::assertNothingPushed();
    }
}
