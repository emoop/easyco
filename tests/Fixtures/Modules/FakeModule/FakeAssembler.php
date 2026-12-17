<?php

namespace Tests\Fixtures\Modules\FakeModule;

use App\Shipments\PreparedShipment;
use App\Shipments\ShipmentDraftAssembler;
use App\Shipments\ShipmentRefusedException;
use App\Shipments\ShipmentRequestAssembler;
use App\Shipments\ShipmentResult;
use EasyCo\Order\Order;
use RuntimeException;

/** X2 fixture: counts its calls and, by PointsProvider::$assemblerMode, hands back the core's draft, throws, refuses, or returns a draft that cannot build its request. */
final class FakeAssembler implements ShipmentDraftAssembler
{
    public function __construct(private readonly ShipmentRequestAssembler $core) {}

    public function assemble(Order $order, string $carrierCode, string $sizeCode, ?string $originRef, array $sender, string $prefix, array $input = []): PreparedShipment
    {
        PointsProvider::$assembled++;
        PointsProvider::$lastInput = $input;
        $size = $sizeCode === '' ? '2' : $sizeCode; // a panel courier has no size button: this fixture borrows the core's draft, which needs one

        return match (PointsProvider::$assemblerMode) {
            'throw' => throw new RuntimeException('assembler failed on purpose'),
            'refuse' => throw new ShipmentRefusedException(ShipmentResult::REFUSAL_PHONE_INVALID),
            'refuse_field' => throw ShipmentRefusedException::forField(ShipmentResult::REFUSAL_BAD_INPUT, PointsProvider::$refusalField, PointsProvider::$refusalLabel),
            'not_a_draft' => $this->notADraft(),
            'broken_draft' => new BrokenDraft($this->core->assemble($order, $carrierCode, $size, $originRef, $sender, $prefix, $input)),
            'tamper' => new TamperedDraft($this->core->assemble($order, $carrierCode, $size, $originRef, $sender, $prefix, $input), PointsProvider::$tamper, PointsProvider::$tamperValue),
            default => $this->core->assemble($order, $carrierCode, $size, $originRef, $sender, $prefix, $input),
        };
    }

    private function notADraft(): PreparedShipment
    {
        // the point: a wrong return is a TypeError the caller must contain
        return (fn () => new \stdClass)();
    }
}
