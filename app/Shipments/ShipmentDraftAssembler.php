<?php

namespace App\Shipments;

use EasyCo\Order\Order;

/**
 * X2 (paid-modules-design.md §1.2, module-api.md): reads an order into the draft of ONE courier's shipment request. The core's ShipmentRequestAssembler is the
 * first implementation (BOX NOW lockers) and the default for every courier. A package that brings a courier's one-click waybills may provide its own for that
 * courier: it binds an implementation under `CarrierRegistration::assemblerKey($code)` and declares it with `ModulePoints::provide(…, ModulePoints::ASSEMBLER, $code,
 * <feature>)`; ShipmentAssemblers then uses it for that courier while the point is usable.
 *
 * An implementation reads the order and the settings and writes nothing; it does no network call. A refusal is a ShipmentRefusedException with a closed reason; any
 * other failure is contained by the caller (logged, the core's assembler is used).
 */
interface ShipmentDraftAssembler
{
    /**
     * @param  string  $sizeCode  the compartment size picked in the core's size buttons; '' when the courier has a panel (X3)
     * @param  array<string, mixed>  $sender  `sender_name`, `sender_phone`, `sender_email`
     * @param  array<string, mixed>  $input  the values of the courier's own panel (X3), exactly as the form held them; [] for the core's panel
     *
     * @throws ShipmentRefusedException
     */
    public function assemble(Order $order, string $carrierCode, string $sizeCode, ?string $originRef, array $sender, string $prefix, array $input = []): PreparedShipment;
}
