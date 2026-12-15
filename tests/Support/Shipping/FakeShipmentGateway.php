<?php

namespace Tests\Support\Shipping;

use EasyCo\Shipping\Carrier\CourierCredentials;
use EasyCo\Shipping\Carrier\CreatedShipment;
use EasyCo\Shipping\Carrier\LabelDocument;
use EasyCo\Shipping\Carrier\LabelFormat;
use EasyCo\Shipping\Carrier\ShipmentRequest;
use EasyCo\Shipping\Contracts\ShipmentGateway;

/** An in-memory gateway that honours the idempotency obligation: the same reference returns the same shipment. */
final class FakeShipmentGateway implements ShipmentGateway
{
    /** @var array<string, CreatedShipment> */
    private array $created = [];

    public int $shipmentsCreated = 0;

    public function create(ShipmentRequest $request, CourierCredentials $credentials): CreatedShipment
    {
        return $this->created[$request->idempotencyReference] ??= $this->make($request);
    }

    private function make(ShipmentRequest $request): CreatedShipment
    {
        $this->shipmentsCreated++;

        return new CreatedShipment($request->carrierCode, $request->idempotencyReference, 'EXT-'.$this->shipmentsCreated, 'TRK-'.$this->shipmentsCreated);
    }

    public function cancel(string $externalId, CourierCredentials $credentials): void {}

    public function labels(array $externalIds, LabelFormat $format, CourierCredentials $credentials): LabelDocument
    {
        return new LabelDocument('%PDF-fake');
    }

    public function track(array $externalIds, CourierCredentials $credentials): array
    {
        return [];
    }

    public function trackingUrl(string $trackingNumber): ?string
    {
        return null;
    }
}
