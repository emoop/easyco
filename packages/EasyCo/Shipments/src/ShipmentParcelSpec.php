<?php

namespace EasyCo\Shipments;

use InvalidArgumentException;

/** One parcel as asked for, before the courier answers: its weight and (BOX NOW) its size code 1 / 2 / 3. */
final class ShipmentParcelSpec
{
    public function __construct(
        public readonly int $weightGrams,
        public readonly ?int $sizeCode = null,
    ) {
        if ($weightGrams < 0) {
            throw new InvalidArgumentException('A parcel weight cannot be negative.');
        }

        if ($sizeCode !== null && $sizeCode < 1) {
            throw new InvalidArgumentException('A parcel size code is a positive number.');
        }
    }
}
