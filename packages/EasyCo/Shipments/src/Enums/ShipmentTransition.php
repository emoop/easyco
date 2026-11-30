<?php

namespace EasyCo\Shipments\Enums;

/** The name of one history row in `shipment_events` (§15.3 D1): one row per state change, plus the label being stored. */
enum ShipmentTransition: string
{
    case CREATED = 'created';
    case FAILED = 'failed';
    case UNKNOWN = 'unknown';
    case RESOLVED_CREATED = 'resolved_created';
    case RESOLVED_NOT_CREATED = 'resolved_not_created';
    case CANCEL_REQUESTED = 'cancel_requested';
    case CANCELLED = 'cancelled';
    case LABEL_STORED = 'label_stored';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $transition): string => $transition->value, self::cases());
    }
}
