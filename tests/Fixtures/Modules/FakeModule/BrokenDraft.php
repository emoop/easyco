<?php

namespace Tests\Fixtures\Modules\FakeModule;

use App\Shipments\PreparedShipment;
use EasyCo\Shipments\ShipmentSpec;
use EasyCo\Shipping\Carrier\ShipmentRequest;
use RuntimeException;

/** A draft that looks fine and fails when it is asked to build the courier request. */
final class BrokenDraft implements PreparedShipment
{
    public function __construct(private readonly PreparedShipment $real) {}

    public function orderId(): string
    {
        return $this->real->orderId();
    }

    public function orderRevision(): int
    {
        return $this->real->orderRevision();
    }

    public function carrierCode(): string
    {
        return $this->real->carrierCode();
    }

    public function toRequest(int $attempt): ShipmentRequest
    {
        throw new RuntimeException('the draft cannot build its request');
    }

    public function toSpec(int $attempt): ShipmentSpec
    {
        return $this->real->toSpec($attempt);
    }
}
