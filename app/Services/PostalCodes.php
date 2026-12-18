<?php

namespace App\Services;

use App\Support\BgPostcodes;
use EasyCo\Values\PostalCode;

/**
 * THE ONE factory of a postal code (VAL-3b, validation-architecture.md §3.1, «Postcode»): `parse($raw, $country)` returns a `PostalCode`, or null when the value is not a postal
 * code of that country. Every path that takes a postcode asks it, through the rule `App\Rules\ValidPostalCode`: the address book (API and account form), checkout (typed, and a saved
 * address used by `address_id`), the order's delivery change, the invoice address and the courier point sync.
 *
 *   - normal form: `PostalCode::normalise()` (trimmed, one space between parts, upper-case);
 *   - Bulgaria: exactly four digits (`BgPostcodes::isPostcode()` is the owner of that pattern; spaces inside are dropped first, «1 000» is «1000»);
 *   - any other country: 1 to 12 characters of letters, digits, a space and a hyphen, with at least one letter or digit. No per-country table: nothing is invented for a country whose
 *     format is not known here, and a value with markup or a control character never passes;
 *   - the country is needed to judge the format: without one the answer is null (the rule says so with its own message, it never lets the value pass).
 */
final class PostalCodes
{
    public const OTHER_MAX_LENGTH = 12;

    private const OTHER_CHARACTERS = '/^[A-Z0-9 -]+$/';

    private const OTHER_HAS_ALNUM = '/[A-Z0-9]/';

    public static function parse(?string $raw, ?string $country): ?PostalCode
    {
        $country = $country === null ? '' : strtoupper(trim($country));

        if ($raw === null || $country === '' || preg_match('/^[A-Z]{2}$/', $country) !== 1) {
            return null;
        }

        $value = PostalCode::normalise($raw);

        if ($country === 'BG') {
            $compact = PostalCode::compact($value);

            return BgPostcodes::isPostcode($compact) ? PostalCode::fromVerifiedParts($compact, $country) : null;
        }

        if ($value === '' || mb_strlen($value) > self::OTHER_MAX_LENGTH || preg_match(self::OTHER_CHARACTERS, $value) !== 1 || preg_match(self::OTHER_HAS_ALNUM, $value) !== 1) {
            return null;
        }

        return PostalCode::fromVerifiedParts($value, $country);
    }

    /** Is it a postal code of that country (the same answer as `parse()`, for a caller that only wants a yes or a no)? */
    public static function isValid(?string $raw, ?string $country): bool
    {
        return self::parse($raw, $country) !== null;
    }

    /** The code in its stored form, or the value as it came when it is not one (a caller that has ALREADY validated it, and only wants the normal form). */
    public static function normalised(?string $raw, ?string $country): ?string
    {
        return self::parse($raw, $country)?->value() ?? $raw;
    }
}
