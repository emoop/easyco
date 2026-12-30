<?php

namespace App\Shipments;

/**
 * module_api 1.3: the cash-on-delivery rule of the core, for an assembler that is not the core's own. The amount to collect in minor units, or null for a prepaid
 * order; the same rule the order block shows and BOX NOW uses (the pending, not voided, not settled payment collected on delivery). One rule, never a second calculation.
 * module_api 1.12: null only when a payment is settled or the order has no payment row; an unpaid bank or online order is refused.
 */
final class CollectOnDelivery
{
    public function __construct(private readonly ShipmentRequestAssembler $assembler) {}

    /**
     * @throws ShipmentRefusedException `cod_state_unclear` (every COD payment is voided or settled, or nothing is paid yet and nothing is collected on delivery: never silently prepaid)
     */
    public function minor(string $orderId): ?int
    {
        return $this->assembler->codMinor($orderId);
    }
}
