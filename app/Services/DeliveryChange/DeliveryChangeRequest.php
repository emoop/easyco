<?php

namespace App\Services\DeliveryChange;

/**
 * What staff asked for in «Промени доставката» (order-delivery-edit-design.md §A). A request only: names, prices, courier codes and point
 * facts are never taken from it, they are read from our own tables by OrderDeliveryChanger. The phone is already E.164 when it can be.
 */
final readonly class DeliveryChangeRequest
{
    public const KIND_ADDRESS = 'address';

    public const KIND_OFFICE = 'office';

    public const KIND_LOCKER = 'locker';

    /** `pointId` of "keep the point the order already has". */
    public const KEEP_POINT = 'current';

    public const KINDS = [self::KIND_ADDRESS, self::KIND_OFFICE, self::KIND_LOCKER];

    public function __construct(
        public string $kind,
        public string $recipientFirstName,
        public string $recipientLastName,
        public string $phone,
        public ?string $country = null,
        public ?string $settlement = null,
        public ?string $postalCode = null,
        public ?string $region = null,
        public ?string $addressLine1 = null,
        public ?string $addressLine2 = null,
        public ?string $methodId = null,
        // Our point id from the list, KEEP_POINT, or null (a described point, or an address).
        public ?string $pointId = null,
        // The described point's text («Не намирам офиса в списъка», or a courier with no list).
        public ?string $describedPoint = null,
        public bool $clearTrackingNumber = false,
        public ?string $note = null,
        // «Задай друга цена»: the amount as typed, in the order's currency; null = no manual price. Read by OrderDeliveryChanger only.
        public ?string $overridePrice = null,
        public ?string $overrideReason = null,
        // «Преизчисли цената»: price the order's own method and kind again by today's rules. Never together with overridePrice.
        public bool $recalculate = false,
    ) {}

    public function isPickup(): bool
    {
        return $this->kind !== self::KIND_ADDRESS;
    }
}
