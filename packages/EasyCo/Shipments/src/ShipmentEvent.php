<?php

namespace EasyCo\Shipments;

use DateTimeImmutable;
use EasyCo\Shipments\Enums\ShipmentEventSource;
use EasyCo\Shipments\Enums\ShipmentTransition;
use InvalidArgumentException;
use LogicException;

/**
 * One row of the shipment's append-only history (`shipment_events`). Never changed after it is stored.
 *
 * `ordinal` is the number of this occurrence of the transition for this shipment (1 for the first `created`, 2 for a second
 * `cancel_requested` after a partial cancel): the third part of the dedupe key `<shipment id>:<transition>:<ordinal>`.
 * `id` is assigned by the repository; the hook's `eventKey` is `shpe:<id>`.
 * `detail` is a short note with NO personal data. `codCollectedMinor` is the door for the cash-on-delivery reconciliation (R4b); nothing writes it yet.
 */
final class ShipmentEvent
{
    private ?int $id;

    public function __construct(
        public readonly ShipmentTransition $transition,
        public readonly ShipmentEventSource $source,
        public readonly int $ordinal,
        public readonly DateTimeImmutable $occurredAt,
        public readonly ?int $staffId = null,
        public readonly ?int $codCollectedMinor = null,
        public readonly ?string $detail = null,
        ?int $id = null,
    ) {
        if ($ordinal < 1) {
            throw new InvalidArgumentException('An event ordinal starts at 1.');
        }

        if ($codCollectedMinor !== null && $codCollectedMinor < 0) {
            throw new InvalidArgumentException('A collected amount cannot be negative.');
        }

        if ($detail !== null && mb_strlen($detail) > 255) {
            throw new InvalidArgumentException('An event detail is at most 255 characters.');
        }

        $this->id = $id;
    }

    public function id(): ?int
    {
        return $this->id;
    }

    /** The storage key, written once by the repository. */
    public function assignId(int $id): void
    {
        if ($this->id !== null) {
            throw new LogicException('A shipment event already has an id.');
        }

        $this->id = $id;
    }

    public function dedupeKey(string $shipmentId): string
    {
        return $shipmentId.':'.$this->transition->value.':'.$this->ordinal;
    }
}
