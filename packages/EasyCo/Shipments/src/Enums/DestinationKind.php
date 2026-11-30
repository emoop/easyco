<?php

namespace EasyCo\Shipments\Enums;

enum DestinationKind: string
{
    case ADDRESS = 'address';
    case OFFICE = 'office';
    case LOCKER = 'locker';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $kind): string => $kind->value, self::cases());
    }
}
