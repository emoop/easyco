<?php

namespace EasyCo\Shipments;

use EasyCo\Shipping\Carrier\TrackingNumber;
use InvalidArgumentException;

/** What the courier (or the staff member resolving an `unknown`) gives for ONE parcel: its sequence number, its id and its tracking number. */
final class CreatedParcel
{
    public function __construct(
        public readonly int $seq,
        public readonly string $externalParcelId,
        public readonly ?string $trackingNumber = null,
    ) {
        if ($seq < 1) {
            throw new InvalidArgumentException('A parcel sequence number starts at 1.');
        }

        if (trim($externalParcelId) === '' || mb_strlen($externalParcelId) > 64) {
            throw new InvalidArgumentException('A parcel id is 1 to 64 characters.');
        }

        if ($trackingNumber !== null && ! TrackingNumber::isValid($trackingNumber)) {
            throw new InvalidArgumentException('A tracking number is '.TrackingNumber::MIN_LENGTH.' to '.TrackingNumber::MAX_LENGTH.' letters, digits or hyphens, or absent.');
        }
    }
}
