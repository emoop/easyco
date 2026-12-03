<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\DB;

/**
 * Turns a fixture order (BuildsRefundableOrders makes street-address ones) into a pick-up point order the way placement leaves it: the delivery type,
 * the courier's code and the point's reference match the `order_pickup_points` row a test adds. A row on a street order is a leftover and is refused.
 */
trait MakesPickupPointOrders
{
    protected function deliverToPickupPoint(string $orderId, string $carrier = 'boxnow', string $reference = '5365'): void
    {
        DB::table('orders')->where('id', $orderId)->update([
            'delivery_type' => 'pickup_point', 'carrier_code' => $carrier, 'pickup_point_reference' => $reference, 'settlement' => 'Sofia',
            'city' => null, 'address_line_1' => null,
        ]);
    }
}
