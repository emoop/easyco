<?php

namespace App\Hooks;

use App\Models\OrderEventModel;
use DateTimeImmutable;
use DateTimeInterface;
use EasyCo\Shipments\ShipmentEvent;
use JsonSerializable;

/**
 * The "when / who / why" of one order fact, passed as the TRAILING argument of the order and refund hooks
 * (courier-integration-design.md §15.13.2 G1, extensibility-design-and-hooks.md §3).
 *
 * It is built from the REAL `order_events` row the call wrote, in the same transaction, so a listener can tie a hook to
 * the history row and be idempotent on `eventKey` (`oe:<order_events.id>`). ONE call makes ONE context, handed to every
 * hook of that call: a refusal (a full cancel from `shipped`) fires `order.status_changed`, `order.returned` and
 * `order.cancelled` with the SAME eventKey. A listener that dedupes should key on (hook name, eventKey).
 *
 * Plain and serialisable on purpose (a queued job can carry it). `staffId` is an id, never a name; `reason` is the
 * operator's own words as stored on the row.
 */
final readonly class HookEventContext implements JsonSerializable
{
    public function __construct(
        public string $eventKey,
        public DateTimeImmutable $occurredAt,
        public ?string $staffId,
        public ?string $reason,
    ) {}

    public static function fromEvent(OrderEventModel $event): self
    {
        /** @var DateTimeInterface $at */
        $at = $event->occurred_at;

        return new self(
            'oe:'.$event->getKey(),
            DateTimeImmutable::createFromInterface($at),
            $event->staff_id === null ? null : (string) $event->staff_id,
            $event->reason === null ? null : (string) $event->reason,
        );
    }

    /**
     * The context of a SHIPMENT fact, from the history row `shipment_events` the call wrote (`shpe:<id>`, §15.13.3 R3). `reason` is null:
     * a shipment event carries no free text.
     */
    public static function fromShipmentEvent(ShipmentEvent $event): self
    {
        return new self('shpe:'.$event->id(), $event->occurredAt, $event->staffId === null ? null : (string) $event->staffId, null);
    }

    /** @return array{eventKey: string, occurredAt: string, staffId: ?string, reason: ?string} */
    public function jsonSerialize(): array
    {
        return [
            'eventKey' => $this->eventKey,
            'occurredAt' => $this->occurredAt->format(DateTimeInterface::ATOM),
            'staffId' => $this->staffId,
            'reason' => $this->reason,
        ];
    }
}
