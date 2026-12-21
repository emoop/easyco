<?php

namespace EasyCo\Inventory\Contracts;

use EasyCo\Inventory\StockLevel;

interface StockLevelRepository
{
    /**
     * The "set absolute quantity" write — upserts keyed on
     * variation_id (the true 1:1 business identity here), not on
     * StockLevel's own surrogate id. See inventory-domain-design.md
     * §8 for why this deliberately differs from every other
     * repository in this codebase. VAL-1: an UNCONDITIONAL overwrite —
     * called only from App\Services\StockAdjuster (pinned by
     * tests/Unit/Architecture/StockWriteCallersTest.php); a form that
     * loaded a quantity earlier uses setIfQuantityIs() instead.
     */
    public function save(StockLevel $stockLevel): void;

    /**
     * Never null — see inventory-domain-design.md §5. When no row
     * exists yet for $variationId, returns a real, not-yet-persisted
     * StockLevel with quantity=0 (id() === null), because "no row"
     * and "zero stock" are the same fact here, not a not-found error.
     */
    public function findByVariationId(string $variationId): StockLevel;

    /**
     * Atomic, single-query conditional UPDATE — never a
     * load/mutate-in-PHP/save() round trip (inventory-domain-design.md
     * §6, the race this exists to prevent). Throws
     * InsufficientStockException if the current quantity is less than
     * $amount, or if no row exists at all (equivalent to 0 available).
     * Real caller: App\Services\CheckoutOrchestrator, at placement.
     */
    public function decrease(string $variationId, int $amount): void;

    /**
     * Atomic. Creates the row (quantity=0) first if none exists yet —
     * increment() alone is a silent no-op against zero matched rows,
     * it does not insert (inventory-domain-design.md §7). Real caller:
     * App\Services\ReturnGoodsRecorder, restocking a returned line
     * (order-lifecycle-design.md §7.1, its own stage 6b-i).
     */
    public function increase(string $variationId, int $amount): void;

    /**
     * Atomic compare-and-swap (inventory-domain-design.md §8a): one
     * conditional UPDATE ... SET quantity = $quantity WHERE quantity =
     * $expected, decided by its affected-row count — never a
     * load/compare-in-PHP/save() round trip. "No row" is quantity 0, so
     * $expected = 0 matches a variation that has no row yet (the row is
     * created at 0 first, exactly as increase() does).
     *
     * @return bool true = the quantity was $expected and is now $quantity;
     *   false = it was something else, and nothing was written.
     */
    public function setIfQuantityIs(string $variationId, int $expected, int $quantity): bool;

    /**
     * VAL-4d.2: the stock rows of variations that are being DELETED (a permanent deletion of the variation itself: App\Services\CatalogDeletion,
     * and the dev-only products:prune-to-original). Not a quantity write: a quantity is set only through StockAdjuster. The `stock_levels`
     * foreign key is restrictOnDelete(), so the caller deletes the rows first, inside its own transaction. Chunked (500 ids a statement);
     * an empty list runs nothing. Callers are pinned by StockWriteCallersTest.
     *
     * @param  list<string>  $variationIds
     * @return int the rows deleted
     */
    public function deleteForVariations(array $variationIds): int;
}
