<?php

namespace EasyCo\Shipments\Exceptions;

use RuntimeException;

/**
 * A write the database refused as a conflict (a unique key, or a state that moved under the writer). The reason is a closed code.
 * Read from SQLSTATE 23000 + the driver code, never from the message text (CLAUDE.md rule 3).
 */
final class ShipmentConflictException extends RuntimeException
{
    /** Another LIVE shipment of the order exists (the unique `live_key`): the caller returns that one. */
    public const LIVE_EXISTS = 'live_exists';

    /** The attempt number is already used by a final shipment of the order (the unique `(order_id, attempt)`): read the next number again. */
    public const ATTEMPT_TAKEN = 'attempt_taken';

    /** The courier's id is already on another shipment of that courier (the unique `(carrier_code, external_id)`). */
    public const EXTERNAL_ID_TAKEN = 'external_id_taken';

    /** The history row is already written (the unique `dedupe_key`): the same fact arrived twice. */
    public const DUPLICATE_EVENT = 'duplicate_event';

    /** The stored shipment is no longer in the state it was loaded in: someone else moved it. */
    public const STALE = 'stale';

    private function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    public static function liveExists(string $orderId): self
    {
        return new self(self::LIVE_EXISTS, "Order {$orderId} already has a live shipment.");
    }

    public static function attemptTaken(string $orderId, int $attempt): self
    {
        return new self(self::ATTEMPT_TAKEN, "Order {$orderId} already has an attempt {$attempt}.");
    }

    public static function externalIdTaken(): self
    {
        return new self(self::EXTERNAL_ID_TAKEN, 'Another shipment of this courier already has that courier id.');
    }

    public static function duplicateEvent(string $dedupeKey): self
    {
        return new self(self::DUPLICATE_EVENT, "The history row {$dedupeKey} is already written.");
    }

    public static function stale(string $shipmentId): self
    {
        return new self(self::STALE, "Shipment {$shipmentId} was changed by someone else since it was loaded.");
    }
}
