<?php

namespace EasyCo\Shipments\Enums;

enum ShipmentPayer: string
{
    case SENDER = 'sender';
    case RECIPIENT = 'recipient';
    case THIRD_PARTY = 'third_party';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $payer): string => $payer->value, self::cases());
    }
}
