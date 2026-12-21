<?php

namespace EasyCo\Inventory\Persistence\Eloquent;

use EasyCo\Inventory\Contracts\StockLevelRepository;
use EasyCo\Inventory\Exceptions\InsufficientStockException;
use EasyCo\Inventory\StockLevel;
use InvalidArgumentException;

/** Maps the StockLevel entity onto stock_levels. */
final class EloquentStockLevelRepository implements StockLevelRepository
{
    public function save(StockLevel $stockLevel): void
    {
        // Upserts keyed on variation_id, not the surrogate id — see
        // Contracts\StockLevelRepository::save()'s own docblock and
        // inventory-domain-design.md §8.
        $model = StockLevelModel::updateOrCreate(
            ['variation_id' => $stockLevel->variationId()],
            ['quantity' => $stockLevel->quantity()],
        );

        if ($stockLevel->id() === null) {
            $stockLevel->assignId((string) $model->id);
        }
    }

    public function findByVariationId(string $variationId): StockLevel
    {
        $model = StockLevelModel::where('variation_id', $variationId)->first();

        return $model !== null
            ? StockLevel::reconstituteFromStorage((string) $model->id, (string) $model->variation_id, $model->quantity)
            : StockLevel::forVariation($variationId, 0);
    }

    /**
     * A single atomic conditional UPDATE — the WHERE quantity >= ?
     * guard and the affected-rows check together are what make this
     * race-safe under concurrent calls, not the domain layer's own
     * quantity >= 0 validation (inventory-domain-design.md §6).
     */
    public function decrease(string $variationId, int $amount): void
    {
        self::assertPositiveAmount($amount);

        $affected = StockLevelModel::where('variation_id', $variationId)
            ->where('quantity', '>=', $amount)
            ->decrement('quantity', $amount);

        if ($affected === 0) {
            throw InsufficientStockException::forVariation($variationId, $amount);
        }
    }

    /**
     * firstOrCreate() first, THEN increment() — increment() alone is
     * a silent no-op against zero matched rows, it does not insert
     * (inventory-domain-design.md §7). Both calls are still atomic
     * individually; the two-step shape is what handles "no row yet",
     * not a race-safety concession.
     */
    public function increase(string $variationId, int $amount): void
    {
        self::assertPositiveAmount($amount);

        StockLevelModel::firstOrCreate(['variation_id' => $variationId], ['quantity' => 0]);

        StockLevelModel::where('variation_id', $variationId)->increment('quantity', $amount);
    }

    /**
     * The row is made to exist at 0 first when $expected is 0 (insertOrIgnore: two callers creating it at once cannot collide on the
     * unique variation_id), then ONE conditional UPDATE decides. MySQL reports CHANGED rows, not matched ones, so a swap to the same
     * value would always read as "0 affected": that case is answered by reading instead, and writes nothing either way.
     */
    public function setIfQuantityIs(string $variationId, int $expected, int $quantity): bool
    {
        if ($expected < 0 || $quantity < 0) {
            throw new InvalidArgumentException("Stock quantities cannot be negative, got expected {$expected} and new {$quantity}.");
        }

        if ($expected === 0) {
            $now = now();
            StockLevelModel::query()->insertOrIgnore(['variation_id' => $variationId, 'quantity' => 0, 'created_at' => $now, 'updated_at' => $now]);
        }

        if ($quantity === $expected) {
            return StockLevelModel::where('variation_id', $variationId)->where('quantity', $expected)->exists();
        }

        return StockLevelModel::where('variation_id', $variationId)
            ->where('quantity', $expected)
            ->update(['quantity' => $quantity]) === 1;
    }

    private static function assertPositiveAmount(int $amount): void
    {
        if ($amount <= 0) {
            throw new InvalidArgumentException("Amount must be positive, got {$amount}.");
        }
    }

    /** VAL-4d.2: see the contract. One DELETE per chunk of ids; the same rows the two raw deletes it replaces removed, nothing else. */
    public function deleteForVariations(array $variationIds): int
    {
        $deleted = 0;

        foreach (array_chunk(array_values(array_unique(array_map('strval', $variationIds))), 500) as $chunk) {
            $deleted += StockLevelModel::whereIn('variation_id', $chunk)->delete();
        }

        return $deleted;
    }
}
