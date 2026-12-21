<?php

namespace EasyCo\Pricing;

use InvalidArgumentException;

/**
 * THE one rounding policy of the shop (validation-architecture.md §3.1, «Percent»; VAL-4c). The only place percent-of-money maths and its rounding happen: a caller never writes `* 10000`, `intdiv()` or `round()` on a
 * discount, a price after a percent, a refund share or a badge — it calls one of the named rules below, so two screens can never round the same percent two ways. Integers only (minor units), never a float.
 * Pinned by tests/Unit/Architecture/RoundingDoorTest.php.
 *
 * THE RULES (decided with the owner, VAL-4c):
 *  1. A CAMPAIGN / PRICE-LIST percent is applied to ONE unit's price: afterPercentOff() gives the price the customer pays, rounded half-up to the minor unit; the line is unit × quantity (so the product page and the cart
 *     show the same price).
 *  2. A PROMO-CODE percent is applied to the SUM of the eligible lines: percentOf() gives the discount, rounded ONCE, half-up. How that discount is split across the lines (for returns) is Money::allocate().
 *  3. The «−X %» BADGE never promises more than the real discount: wholePercentOff() rounds DOWN (12.5 % → 12).
 *  4. A REFUND of a line, unit by unit, keeps the remainder on the LAST unit: cumulativeShare() is a telescoping floor, 10.00 × 3 → 3.33 / 3.33 / 3.34, and the shares of any sequence of partial returns add up to the whole.
 *  - halfUp() is the primitive under 1 and 2 (and under the tax of a Price, which is a percent of money as well): .5 and above rounds away from zero.
 */
final class Rounding
{
    /** Integer division, rounded half-up (.5 and above away from zero); never a float. */
    public static function halfUp(int $numerator, int $denominator): int
    {
        if ($denominator === 0) {
            throw new InvalidArgumentException('Rounding::halfUp(): the denominator must not be zero.');
        }

        $sign = ($numerator < 0) === ($denominator < 0) ? 1 : -1;
        $numerator = abs($numerator);
        $denominator = abs($denominator);

        $quotient = intdiv($numerator, $denominator);
        $remainder = $numerator - ($quotient * $denominator);

        if ($remainder * 2 >= $denominator) {
            $quotient++;
        }

        return $sign * $quotient;
    }

    /** A promo-code percent of an amount (rule 2): the discount, rounded once, half-up. Pass the SUM of the eligible lines. */
    public static function percentOf(Money $amount, BasisPoints $rate): Money
    {
        return Money::fromMinorUnits(self::halfUp($amount->minorValue() * $rate->value(), BasisPoints::MAX), $amount->currency());
    }

    /** The price after a campaign / price-list percent off (rule 1): ONE unit's price × (100 % − percent), rounded half-up. Multiply by the quantity afterwards, never before. */
    public static function afterPercentOff(Money $unitPrice, BasisPoints $off): Money
    {
        return Money::fromMinorUnits(self::halfUp($unitPrice->minorValue() * (BasisPoints::MAX - $off->value()), BasisPoints::MAX), $unitPrice->currency());
    }

    /** The «−X %» of a discounted price as a whole number, rounded DOWN (rule 3); 0 when the final price is not below a positive regular price. */
    public static function wholePercentOff(int $regularMinor, int $finalMinor): int
    {
        if ($regularMinor <= 0 || $finalMinor >= $regularMinor) {
            return 0;
        }

        return intdiv(100 * ($regularMinor - max(0, $finalMinor)), $regularMinor);
    }

    /**
     * The total share after $units of $parts units (rule 4): floor(total × units / parts). The share of the next $k units is cumulativeShare(…, r + k) − cumulativeShare(…, r), so any sequence of partial returns
     * adds up to the total, to the minor unit.
     */
    public static function cumulativeShare(Money $total, int $parts, int $units): Money
    {
        if ($parts < 1 || $units < 0 || $units > $parts) {
            throw new InvalidArgumentException("Rounding::cumulativeShare(): {$units} of {$parts} units is not a share.");
        }

        return Money::fromMinorUnits(intdiv($total->minorValue() * $units, $parts), $total->currency());
    }
}
