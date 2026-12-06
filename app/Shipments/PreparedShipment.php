<?php

namespace App\Shipments;

use EasyCo\Shipments\ShipmentSpec;
use EasyCo\Shipping\Carrier\ShipmentRequest;

/**
 * What ShipmentService needs from a draft, whoever built it (X2, module-api.md): the order and its revision when it was read, the courier, and the two things a
 * draft makes for ONE attempt: the request for the courier and the spec of the shipment row. The core's own ShipmentDraft (BOX NOW) implements it; a module's
 * assembler returns its own.
 *
 * It holds the recipient's name, phone and e-mail, so like ShipmentDraft it lives in memory for one create() call only: never stored, logged or serialised. The
 * spec (and the snapshot in it) carries NO contact field.
 */
interface PreparedShipment
{
    public function orderId(): string;

    /** The order's edit_revision when it was read: the attempt is opened only while it is still the order's (`order_changed`). */
    public function orderRevision(): int;

    public function carrierCode(): string;

    public function toRequest(int $attempt): ShipmentRequest;

    public function toSpec(int $attempt): ShipmentSpec;
}
