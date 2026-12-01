<?php

namespace EasyCo\Shipping\Carrier;

/** One parcel of a shipment request: its weight in grams and the courier's own size code (BOX NOW: "1" / "2" / "3"). No personal data. */
final class ParcelSpec
{
    public function __construct(
        public readonly int $weightGrams,
        public readonly ?string $sizeCode = null,
    ) {
        CarrierValue::nonNegative(self::class, 'weightGrams', $weightGrams);

        if ($sizeCode !== null) {
            CarrierValue::nonEmpty(self::class, 'sizeCode', $sizeCode, 16);
        }
    }
}
