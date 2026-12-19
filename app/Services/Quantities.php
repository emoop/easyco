<?php

namespace App\Services;

use EasyCo\Values\Quantity;

/**
 * THE ONE factory of a quantity (VAL-4a, validation-architecture.md §3.1, «Quantity»): `parse($raw, $max)` returns a `Quantity`, or null when the value is not one.
 *
 *   - accepted: an integer, or a string of digits only (spaces around it are dropped: " 2 " is 2);
 *   - refused: "1.5", "1e2", "-1", "0", "", a float (1.5 AND 2.0), a boolean, a list, null. Nothing is ever cut into a whole number;
 *   - `$max` null is the cart line cap, {@see self::CART_LINE_MAX}; a caller with another limit passes it.
 *
 * The cap is written HERE and nowhere else (the storefront script holds a copy, pinned by QuantityDoorTest): the cart add and change, the guest-cart merge, a cart read from storage,
 * the product page's counter and a line added in the admin order editor all use it.
 */
final class Quantities
{
    /** The most one cart line holds, and the most one add in the order editor takes (the storefront's own limit). */
    public const CART_LINE_MAX = 99;

    public static function parse(mixed $raw, ?int $max = null): ?Quantity
    {
        $max ??= self::CART_LINE_MAX;

        if (is_string($raw)) {
            $digits = trim($raw);

            if (! ctype_digit($digits)) {
                return null;
            }

            // leading zeros are only digits; FILTER_VALIDATE_INT also refuses a number too large for an integer instead of clamping it
            $raw = filter_var(ltrim($digits, '0'), FILTER_VALIDATE_INT);
        }

        return is_int($raw) && $raw >= 1 && $raw <= $max ? Quantity::fromVerifiedParts($raw) : null;
    }
}
