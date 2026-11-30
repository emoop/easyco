<?php

namespace EasyCo\Shipments\Enums;

/**
 * Who or what wrote a history row. COUR-3a records `staff` and `system` only; `webhook` and `poll` are the room left for COUR-3b
 * (the column and its CHECK already accept them, nothing in this package writes them yet).
 */
enum ShipmentEventSource: string
{
    case STAFF = 'staff';
    case SYSTEM = 'system';
    case WEBHOOK = 'webhook';
    case POLL = 'poll';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $source): string => $source->value, self::cases());
    }
}
