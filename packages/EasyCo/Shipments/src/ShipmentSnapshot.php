<?php

namespace EasyCo\Shipments;

use DateTimeImmutable;
use DateTimeInterface;
use JsonSerializable;

/**
 * The ONLY thing a shipment hook passes about a shipment (courier-integration-design.md §15.13.3 R6): plain, serialisable, with ids, codes and
 * amounts. NO recipient name, phone, e-mail or address, no token, no header, no snapshot of a request or an answer. A locker reference is a public
 * location, not personal data. Built by the app layer that fires the hook (the package itself never fires one, rule 10).
 */
final readonly class ShipmentSnapshot implements JsonSerializable
{
    /**
     * @param  list<array{seq: int, externalParcelId: ?string, trackingNumber: ?string, sizeCode: ?string, weightGrams: int}>  $parcels
     */
    public function __construct(
        public string $id,
        public string $orderId,
        public string $carrierCode,
        public int $attempt,
        public string $reference,
        public string $state,
        public ?string $externalId,
        public ?string $trackingNumber,
        public string $destinationKind,
        public ?string $destinationRef,
        public ?int $codMinor,
        public string $currency,
        public ?int $declaredValueMinor,
        public int $weightGrams,
        public int $parcelCount,
        public array $parcels,
        public ?string $errorCode,
        public ?string $createdBy,
        public DateTimeImmutable $createdAt,
    ) {}

    public static function of(Shipment $shipment): self
    {
        return new self(
            id: (string) $shipment->id(),
            orderId: $shipment->orderId(),
            carrierCode: $shipment->carrierCode(),
            attempt: $shipment->attempt(),
            reference: $shipment->reference(),
            state: $shipment->state()->value,
            externalId: $shipment->externalId(),
            trackingNumber: $shipment->trackingNumber(),
            destinationKind: $shipment->destinationKind()->value,
            destinationRef: $shipment->destinationRef(),
            codMinor: $shipment->codMinor(),
            currency: $shipment->currency(),
            declaredValueMinor: $shipment->declaredValueMinor(),
            weightGrams: $shipment->weightGrams(),
            parcelCount: $shipment->parcelCount(),
            parcels: array_map(static fn (ShipmentParcel $p): array => [
                'seq' => $p->seq,
                'externalParcelId' => $p->externalParcelId,
                'trackingNumber' => $p->trackingNumber,
                'sizeCode' => $p->sizeCode === null ? null : (string) $p->sizeCode,
                'weightGrams' => $p->weightGrams,
            ], $shipment->parcels()),
            errorCode: $shipment->errorCode(),
            createdBy: $shipment->createdBy() === null ? null : (string) $shipment->createdBy(),
            createdAt: $shipment->createdAt() ?? new DateTimeImmutable,
        );
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [...get_object_vars($this), 'createdAt' => $this->createdAt->format(DateTimeInterface::ATOM)];
    }
}
