<?php

namespace App\Shipments;

/**
 * module_api 1.3: the cash-on-delivery rule of the core, for an assembler that is not the core's own. The amount to collect in minor units, or null for a prepaid
 * order; the same rule the order block shows and BOX NOW uses (the pending, not voided, not settled COD payment). One rule, never a second calculation.
 */
final class CollectOnDelivery
{
    public function __construct(private readonly ShipmentRequestAssembler $assembler) {}

    /**
     * @throws ShipmentRefusedException `cod_state_unclear` (every COD payment is voided or settled: the parcel may have to collect money, so it is never silently prepaid)
     */
    public function minor(string $orderId): ?int
    {
        return $this->assembler->codMinor($orderId);
    }
}
