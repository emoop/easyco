<?php

namespace App\Couriers;

use EasyCo\Order\Enums\OrderDeliveryType;

/**
 * THE ONE RULE «does the order's `order_pickup_points` row still describe where the order goes?» (order-delivery-edit-design.md §0.1, stage 1).
 *
 * It matches only when the order is delivered to a pick-up point AND the order's `carrier_code` is the row's AND the order's `pickup_point_reference`
 * is the row's `external_ref`. Anything else is a leftover (an edit moved the order away) and no reader may send a parcel or raise a flag by it.
 * The comparison is exact: placing an order with a point from a courier's list writes both values from that very point.
 */
final class PickupPointMatch
{
    public static function matches(?string $deliveryType, ?string $carrierCode, ?string $reference, ?string $pointCarrierCode, ?string $pointReference): bool
    {
        return $deliveryType === OrderDeliveryType::PICKUP_POINT->value
            && $carrierCode !== null && $carrierCode === $pointCarrierCode
            && $reference !== null && $reference === $pointReference;
    }

    /** The same rule as an SQL condition over an `orders` table (or alias) and an `order_pickup_points` one. Only constants and the caller's own aliases are in it. */
    public static function sql(string $orders, string $points): string
    {
        return "{$orders}.delivery_type = '".OrderDeliveryType::PICKUP_POINT->value."' AND {$orders}.carrier_code = {$points}.carrier_code "
            ."AND {$orders}.pickup_point_reference = {$points}.external_ref";
    }
}
