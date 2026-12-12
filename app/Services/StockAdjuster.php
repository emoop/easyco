<?php

namespace App\Services;

use EasyCo\Inventory\Contracts\StockLevelRepository;
use InvalidArgumentException;

/**
 * VAL-1 (VAL-0 #2): THE ONE PLACE a stock quantity is SET. Before it, the admin forms wrote the number the form had LOADED as an absolute
 * value on save: a checkout that sold 3 of 10 while the page was open was undone by a save that left the stock field alone (10 again),
 * and overwritten by one that changed it.
 *
 *  - setIfUnchanged(): what a form or a client that READ a quantity earlier uses. A compare-and-swap in ONE conditional UPDATE
 *    (StockLevelRepository::setIfQuantityIs(), affected rows decide): it writes only if the stock is still what was read, and otherwise
 *    writes nothing and reports the quantity it is now. Used by the product edit pages (simple and variable) and by the API when the
 *    caller sends `expected_quantity`.
 *  - set(): the unconditional absolute set, for a writer that IS the source of truth (an external system through
 *    PUT /api/variations/{id}/stock without `expected_quantity`) or a variation that has no stock yet (a product being created).
 *
 * TWO DOORS, one each (VAL-1.1): StockAdjuster is the door for SETTING a quantity; a ± CHANGE goes through the atomic
 * StockLevelRepository::increase() / decrease() — single conditional statements, called directly by checkout, the order editor and
 * returns. There is no ± method here: it had no caller, and a second door to the same two statements would only invite drift.
 *
 * StockLevelRepository::save() and setIfQuantityIs() are called from nowhere else in app/ or the packages
 * (tests/Unit/Architecture/StockWriteCallersTest.php pins it).
 */
final class StockAdjuster
{
    /** stock_levels.quantity is an unsigned INT. */
    public const MAX_QUANTITY = 4294967295;

    public function __construct(
        private readonly StockLevelRepository $stockLevels,
    ) {}

    /**
     * Sets the stock to $quantity ONLY if it is still $expected. Asking for the value it already has writes nothing and succeeds when
     * the stock really is $expected.
     */
    public function setIfUnchanged(string $variationId, int $expected, int $quantity): StockSwap
    {
        self::assertQuantity($expected);
        self::assertQuantity($quantity);

        if ($this->stockLevels->setIfQuantityIs($variationId, $expected, $quantity)) {
            return new StockSwap(true, $quantity);
        }

        return new StockSwap(false, $this->stockLevels->findByVariationId($variationId)->quantity());
    }

    /** The unconditional absolute set — see the class docblock for who may use it. */
    public function set(string $variationId, int $quantity): void
    {
        self::assertQuantity($quantity);

        $stockLevel = $this->stockLevels->findByVariationId($variationId);
        $stockLevel->setQuantity($quantity);
        $this->stockLevels->save($stockLevel);
    }

    private static function assertQuantity(int $quantity): void
    {
        if ($quantity < 0 || $quantity > self::MAX_QUANTITY) {
            throw new InvalidArgumentException("A stock quantity must be 0 to ".self::MAX_QUANTITY.", got {$quantity}.");
        }
    }
}
