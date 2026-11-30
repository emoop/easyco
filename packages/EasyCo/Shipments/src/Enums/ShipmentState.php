<?php

namespace EasyCo\Shipments\Enums;

/**
 * The six states of a shipment (courier-integration-design.md §6.1, §15.4).
 *
 * LIVE = the order has a waybill that exists or may exist at the courier: `requesting`, `created`, `unknown`, `cancel_requested`.
 * At most ONE live shipment per order is allowed, and the database enforces it (the generated `live_key`, shp_one_live_uq).
 * `cancelled` and `failed` are final: nothing leaves them, and a new attempt is a NEW row (rule 4).
 */
enum ShipmentState: string
{
    case REQUESTING = 'requesting';
    case CREATED = 'created';
    case CANCEL_REQUESTED = 'cancel_requested';
    case CANCELLED = 'cancelled';
    case FAILED = 'failed';
    case UNKNOWN = 'unknown';

    public function isLive(): bool
    {
        return match ($this) {
            self::REQUESTING, self::CREATED, self::UNKNOWN, self::CANCEL_REQUESTED => true,
            self::CANCELLED, self::FAILED => false,
        };
    }

    public function isFinal(): bool
    {
        return ! $this->isLive();
    }

    /** @return list<string> the state values, in the order the CHECK constraint lists them */
    public static function values(): array
    {
        return array_map(static fn (self $state): string => $state->value, self::cases());
    }
}
