<?php

namespace EasyCo\Shipments;

use DateTimeImmutable;

/**
 * One parcel of a shipment (`shipment_parcels`). Immutable: the aggregate replaces it when the courier answers.
 * `id` is the storage key, null until the parcel is stored.
 */
final class ShipmentParcel
{
    public function __construct(
        public readonly int $seq,
        public readonly int $weightGrams,
        public readonly ?int $sizeCode = null,
        public readonly ?string $externalParcelId = null,
        public readonly ?string $trackingNumber = null,
        public readonly ?string $carrierStatus = null,
        public readonly ?DateTimeImmutable $lastEventAt = null,
        public readonly ?int $id = null,
    ) {}

    public function withCourierAnswer(CreatedParcel $answer): self
    {
        return new self($this->seq, $this->weightGrams, $this->sizeCode, $answer->externalParcelId, $answer->trackingNumber, $this->carrierStatus, $this->lastEventAt, $this->id);
    }

    public function withId(int $id): self
    {
        return new self($this->seq, $this->weightGrams, $this->sizeCode, $this->externalParcelId, $this->trackingNumber, $this->carrierStatus, $this->lastEventAt, $id);
    }
}
