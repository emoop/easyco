<?php

namespace App\Services\DeliveryChange;

/**
 * The payload of `order.delivery_changed` (order-delivery-edit-design.md §E): ids, codes and amounts only, NO personal data, so a listener may
 * log or queue it. The history line (with the addresses and names) is in the hook's context, which must not be logged.
 */
final readonly class DeliveryChangeSummary
{
    public function __construct(
        public string $orderId,
        public int $revision,
        public ?string $oldMethodCode,
        public ?string $newMethodCode,
        public ?string $oldCarrierCode,
        public ?string $newCarrierCode,
        public ?string $oldKind,
        public string $newKind,
        public ?string $oldPointRef,
        public ?string $newPointRef,
        public int $oldShippingMinor,
        public int $computedShippingMinor,
        public int $newShippingMinor,
        public int $oldTotalMinor,
        public int $newTotalMinor,
        public string $currency,
        public bool $priceOverridden,
        public bool $destinationChanged,
    ) {}
}
