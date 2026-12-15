<?php

namespace EasyCo\Shipping\Carrier;

/**
 * THE ONE RULE for a tracking (waybill) number, from every source: typed by staff, answered by a courier's gateway, handed over by a module
 * (SEC-5d; validation-architecture.md §3). Nothing else in the code names a length or a pattern for it.
 *
 *  - characters: letters, digits and hyphens (the pattern staff have always had to type);
 *  - length: 4 to 64. 64 is the width of the narrowest column that stores a number: `shipments.tracking_number` and `shipment_parcels.tracking_number` are
 *    VARCHAR(64) (`orders.tracking_number` is VARCHAR(255)). A number the narrowest column cannot hold is never accepted anywhere, so the order, the
 *    shipment and its parcels always agree on what a number may be.
 *
 * A value object over a plain string: no framework, no state. It does not trim: callers that take typed input trim first (`normalise()`).
 */
final class TrackingNumber
{
    public const MIN_LENGTH = 4;

    /** The width of the narrowest column that stores a tracking number (shipments, shipment_parcels). */
    public const MAX_LENGTH = 64;

    public const PATTERN = '/^[A-Za-z0-9-]{4,64}$/D';

    private function __construct() {}

    /** The number as it is compared and stored: surrounding white space removed; a blank value is no number (null). */
    public static function normalise(?string $number): ?string
    {
        $number = $number === null ? null : trim($number);

        return $number === null || $number === '' ? null : $number;
    }

    public static function isValid(?string $number): bool
    {
        return $number !== null && preg_match(self::PATTERN, $number) === 1;
    }
}
