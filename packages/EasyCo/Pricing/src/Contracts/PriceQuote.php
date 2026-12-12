<?php

namespace EasyCo\Pricing\Contracts;

use EasyCo\Pricing\Money;
use EasyCo\Pricing\Price;

/**
 * Regular price = what the Price List says before any rule/special-price
 * adjustment. Final price = the resolved price the customer actually pays.
 * When they're equal, the item simply isn't discounted right now — see
 * pricing-domain-design.md §4.1.
 */
final class PriceQuote
{
    public function __construct(
        public readonly Price $regular,
        public readonly Price $final,
    ) {
    }

    /**
     * «On sale» (VAL-1, VAL-0 #17): the final price is LOWER than the regular one — isOnSale(), the one definition. A final price above
     * the regular one (a legacy manual sale row written before RestrictedPriceWriteGuard was wired in) is not a sale: before VAL-1 this
     * said "!=" and checkout called such a line discounted while the order editor did not.
     */
    public function isDiscounted(): bool
    {
        return self::isOnSale($this->regular->gross(), $this->final->gross());
    }

    /**
     * THE definition of «on sale», for anything that holds a regular and a final UNIT price: a quote (isDiscounted()), a sale line's
     * snapshot in the order editor, exclude_sale_items everywhere. Both amounts in the same currency.
     */
    public static function isOnSale(Money $regularUnit, Money $finalUnit): bool
    {
        return $finalUnit->subtract($regularUnit)->isNegative();
    }
}
