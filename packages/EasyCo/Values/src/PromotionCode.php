<?php

namespace EasyCo\Values;

/**
 * THE one normal form of a promo code (validation-architecture.md §3.1, VAL-4c): trimmed and lower-cased, multibyte-safe, so «Лято10», «ЛЯТО10» and « лято10 » are ONE code in every script. A code is stored in this form
 * (Promotion), a customer's typed code is turned into it before it is stored on a cart (Cart) and before it is looked up (the repository) — the lookup compares two normal forms and never depends on a database collation.
 *
 * This is NOT a validity check: an empty result is the caller's refusal to make, and the plain-text rules of a code (length, control characters) stay with the entry that takes it.
 *
 * Pure PHP, no framework (the same kind of door as EmailAddress::normalise()).
 */
final class PromotionCode
{
    private function __construct()
    {
    }

    public static function normalise(string $raw): string
    {
        return mb_strtolower(trim($raw));
    }
}
