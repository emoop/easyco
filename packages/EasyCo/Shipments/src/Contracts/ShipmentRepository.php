<?php

namespace EasyCo\Shipments\Contracts;

use EasyCo\Shipments\Exceptions\ShipmentConflictException;
use EasyCo\Shipments\Shipment;

/**
 * The store of shipments (courier-integration-design.md §6.1). A shipment is NEVER deleted (rule 4): there is no delete here.
 *
 * It decides no workflow rule; the aggregate refuses bad moves, the DATABASE refuses a second live shipment per order. A collision is read by
 * SQLSTATE 23000 + the driver code and surfaces as ShipmentConflictException with a closed reason.
 */
interface ShipmentRepository
{
    /**
     * Stores a NEW shipment (assigns its id, its parcels' ids and its events' ids) or writes the moves of a stored one, in ONE transaction:
     * the shipment row, its parcels and its pending history rows.
     *
     * @throws ShipmentConflictException LIVE_EXISTS / ATTEMPT_TAKEN (a new shipment), EXTERNAL_ID_TAKEN, DUPLICATE_EVENT, STALE (a stored one)
     */
    public function save(Shipment $shipment): void;

    public function findById(string $id): ?Shipment;

    /** The order's live shipment (requesting, created, unknown, cancel_requested), if any. */
    public function findLiveByOrderId(string $orderId): ?Shipment;

    /** @return list<Shipment> every attempt of the order, oldest attempt first */
    public function findByOrderId(string $orderId): array;

    /** The number the next attempt of the order should take: the highest stored + 1, or 1. A read only: the unique `(order_id, attempt)` is the guard. */
    public function nextAttemptFor(string $orderId): int;
}
