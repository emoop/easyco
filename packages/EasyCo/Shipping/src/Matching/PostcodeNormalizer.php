<?php

namespace EasyCo\Shipping\Matching;

use EasyCo\Values\PostalCode;

/**
 * THE one postcode normalization for COMPARING: trim, remove ALL whitespace (ASCII and every
 * Unicode separator), uppercase — "sw1a 1aa" and " SW1A1AA " both become
 * "SW1A1AA". It is `PostalCode::compact()` (VAL-3b: the postal code's normal forms live in
 * one class, this name is what the zone code has always called). ShippingZone applies it once when a zone is built; ZoneMatcher
 * applies it to the destination's postcode, so the two sides are normalized
 * exactly alike and then compared exactly.
 */
final class PostcodeNormalizer
{
    public static function normalize(string $postcode): string
    {
        return PostalCode::compact($postcode);
    }
}
