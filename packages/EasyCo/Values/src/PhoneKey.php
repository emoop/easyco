<?php

namespace EasyCo\Values;

/**
 * THE ONE place a phone identity key is written (validation-architecture.md §3.1). A key is a plain string with its TYPE in its first characters, so the two
 * kinds can never be mixed up in a column or a comparison:
 *
 *  - `+359888123456` — a number that was read by libphonenumber: its E.164 form, exact (a plus and 7 to 15 digits). Two spellings of one number («0888…»,
 *    «+359 888…», «00359888…», «888…» in a Bulgarian delivery) are one key; a Greek national number in a Bulgarian shop keys by the country it is delivered to.
 *  - `u:888123456` — a legacy value that could not be read (an old row, a number the library refuses): `u:` and the last nine of its digits. It matches
 *    only another unread value, never an E.164 key; fewer than nine digits is no key at all.
 *
 * `PhoneNumber::key()` and `UnverifiedPhone::key()` are the only callers of the two `for…()` builders; the CHECK on `orders.phone_key` and `order_blocks`
 * pins the two shapes in the database (PATTERN).
 */
final class PhoneKey
{
    public const UNVERIFIED_DIGITS = 9;

    public const E164_PATTERN = '/^\+[1-9][0-9]{6,14}$/';

    public const UNVERIFIED_PATTERN = '/^u:[0-9]{9}$/';

    /** The two shapes as one SQL REGEXP (MySQL / MariaDB), for the CHECK constraints. */
    public const SQL_REGEXP = '^([+][1-9][0-9]{6,14}|u:[0-9]{9})$';

    /** @internal PhoneNumber::key() */
    public static function forE164(string $e164): string
    {
        return $e164;
    }

    /** @internal UnverifiedPhone::key() */
    public static function forUnverifiedDigits(string $digits): string
    {
        return 'u:'.substr($digits, -self::UNVERIFIED_DIGITS);
    }

    /**
     * The key of a phone as it is STORED on a row (a validated phone is stored as E.164): an E.164 value keys as itself, anything else is a legacy value and
     * keys as an UnverifiedPhone (or as nothing, under nine digits). The pure-PHP fallback of the Order package; the app resolves a legacy value with the
     * delivery country first (`App\Services\PhoneKeys`).
     */
    public static function forStored(?string $stored): ?string
    {
        if (self::isE164($stored)) {
            return self::forE164((string) $stored);
        }

        return UnverifiedPhone::tryFrom($stored)?->key();
    }

    public static function isKey(?string $key): bool
    {
        return $key !== null && (preg_match(self::E164_PATTERN, $key) === 1 || preg_match(self::UNVERIFIED_PATTERN, $key) === 1);
    }

    /** True when `$text` is already an E.164 number (what a validated phone is stored as). */
    public static function isE164(?string $text): bool
    {
        return $text !== null && preg_match(self::E164_PATTERN, $text) === 1;
    }
}
