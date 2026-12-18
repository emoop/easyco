<?php

namespace App\Services;

use EasyCo\Order\Contracts\PhoneKeyReader;
use EasyCo\Values\UnverifiedPhone;

/**
 * THE ONE phone identity key (VAL-3, validation-architecture.md §3.1), asked by every caller: the order repository (phone_key on every save), the
 * rebuild migration and command, the promotion identity, the block check at checkout, order blocks (typed or taken from an order), the block hint,
 * the customer page and list search, the privacy hash and its suppression check.
 *
 * `for($raw, $deliveryCountry)`: the number is read by `PhoneNumbers::parse()` in the country it is DELIVERED to (a national number needs one; a number
 * written with `+` or `00` belongs to any), and its key is `PhoneNumber::key()` (the E.164 form). A value that cannot be read is an `UnverifiedPhone`
 * with its own key (`u:` and the last nine digits), never mixed with the first kind; under nine digits there is no key.
 *
 * The country is the order's DELIVERY country, never the store's: a Greek national number in a Bulgarian shop is keyed by the country it is delivered to.
 * A block that staff type by hand asks for that country.
 */
final class PhoneKeys implements PhoneKeyReader
{
    public static function for(?string $raw, ?string $deliveryCountry): ?string
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }

        return PhoneNumbers::parse($raw, $deliveryCountry)?->key() ?? UnverifiedPhone::tryFrom($raw)?->key();
    }

    public function key(?string $phone, ?string $deliveryCountry): ?string
    {
        return self::for($phone, $deliveryCountry);
    }
}
