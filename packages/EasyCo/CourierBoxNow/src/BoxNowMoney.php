<?php

namespace EasyCo\CourierBoxNow;

use InvalidArgumentException;

/** THE one place an integer in minor units becomes BOX NOW's money string (courier-integration-design.md §15.3 D2): `1250` -> "12.50". No floats. */
final class BoxNowMoney
{
    public static function format(int $minor): string
    {
        if ($minor < 0) {
            throw new InvalidArgumentException('An amount must not be negative.');
        }

        return intdiv($minor, 100).'.'.str_pad((string) ($minor % 100), 2, '0', STR_PAD_LEFT);
    }
}
