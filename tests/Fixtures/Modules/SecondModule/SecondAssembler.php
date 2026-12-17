<?php

namespace Tests\Fixtures\Modules\SecondModule;

use App\Shipments\PreparedShipment;
use App\Shipments\ShipmentDraftAssembler;
use EasyCo\Order\Order;
use LogicException;

/** A distinguishable assembler class: the tests only look at WHICH class the container gives, it is never asked to assemble. */
final class SecondAssembler implements ShipmentDraftAssembler
{
    public function assemble(Order $order, string $carrierCode, string $sizeCode, ?string $originRef, array $sender, string $prefix, array $input = []): PreparedShipment
    {
        throw new LogicException('the second module\'s assembler must not run: it holds no seat');
    }
}
