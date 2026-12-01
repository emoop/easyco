<?php

namespace EasyCo\Shipping\Carrier;

/** One parcel of a shipment request: its weight in grams and the courier's own size code (BOX NOW: "1" / "2" / "3"). No personal data. */
final class ParcelSpec
{
    /**
     * THE ONE PLACEHOLDER for a parcel whose weight is not known (1 kg), in one place: the order-to-request assembler and the BOX NOW request both use it.
     * Not documented by BOX NOW (the guide says send 1, the web page 0): the owner confirms it with them (courier-integration-design.md §15.12 BN-4).
     */
    public const UNKNOWN_WEIGHT_FALLBACK_GRAMS = 1000;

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
