<?php

namespace App\Services;

use EasyCo\Order\Enums\OrderDeliveryType;

/**
 * The WHOLE replacement delivery snapshot of one delivery change, in the fields Order::reviseDelivery() takes — never a partial patch, because
 * reviseDelivery() replaces the snapshot atomically and re-runs the same delivery-type exclusivity validation create() does.
 *
 * A plain carrier (public readonly fields, no behaviour), built by App\Services\DeliveryChange\OrderDeliveryChanger.
 * Validation is Order's own job, not this class's.
 */
final class OrderDeliveryChange
{
    public function __construct(
        public readonly OrderDeliveryType $deliveryType,
        public readonly string $recipientFirstName,
        public readonly string $recipientLastName,
        public readonly string $phone,
        public readonly ?string $country = null,
        public readonly ?string $city = null,
        public readonly ?string $postalCode = null,
        public readonly ?string $addressLine1 = null,
        public readonly ?string $addressLine2 = null,
        public readonly ?string $carrierCode = null,
        public readonly ?string $pickupPointReference = null,
        public readonly ?string $settlement = null,
        // The region of a street address (checkout RN-1), replaced with the rest of the delivery; null for a pickup point. Staff are NOT bound
        // by the merchant's per-country region rule: it governs what a CUSTOMER types (the edit form checks only the length and plain text).
        public readonly ?string $region = null,
        // The DESCRIBED pick-up point's text (checkout form v2, section 3): what the customer typed; null = keep the order's own text.
        public readonly ?string $pickupPointAddress = null,
        // COUR-2c: the point's name and kind ('office' | 'locker'), read from our own point row or kept from the order; null for a street address.
        public readonly ?string $pickupPointName = null,
        public readonly ?string $pickupPointKind = null,
    ) {}
}
