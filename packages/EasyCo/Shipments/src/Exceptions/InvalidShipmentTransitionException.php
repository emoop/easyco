<?php

namespace EasyCo\Shipments\Exceptions;

use EasyCo\Shipments\Enums\ShipmentState;
use InvalidArgumentException;

/**
 * A shipment state move was refused (courier-integration-design.md §6.2: "refuses rather than normalises"). The reason is a closed code
 * the application layer can name and translate; the message never repeats a free-text value.
 */
final class InvalidShipmentTransitionException extends InvalidArgumentException
{
    /** The shipment is not in a state the move starts from. */
    public const WRONG_STATE = 'wrong_state';

    /** The shipment is `cancelled` or `failed`: nothing leaves these. */
    public const FINAL_STATE = 'final_state';

    /** The courier's answer does not match the shipment's parcels (a missing, extra or blank parcel id). */
    public const PARCELS_MISMATCH = 'parcels_mismatch';

    private function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    public static function from(ShipmentState $from, string $move): self
    {
        return $from->isFinal()
            ? new self(self::FINAL_STATE, "A {$from->value} shipment is final: \"{$move}\" is refused.")
            : new self(self::WRONG_STATE, "A shipment in state {$from->value} cannot \"{$move}\".");
    }

    public static function parcelsMismatch(string $why): self
    {
        return new self(self::PARCELS_MISMATCH, 'The courier answer does not match the shipment parcels: '.$why.'.');
    }
}
