<?php

namespace Tests\Support\Shipping;

use EasyCo\Shipping\Carrier\PickupPoint;
use EasyCo\Shipping\Carrier\PickupPointKind;
use EasyCo\Shipping\Carrier\ShippingContext;
use EasyCo\Shipping\Carrier\ShippingQuote;

/** Helpers to build the value objects the fakes return. */
final class Fakes
{
    public static function quote(int $amount = 500, string $currency = 'EUR'): ShippingQuote
    {
        return new ShippingQuote('office', 'To office', $amount, $currency);
    }

    public static function point(string $carrier = 'acme', string $country = 'BG'): PickupPoint
    {
        return new PickupPoint($carrier, 'P-1', 'Acme office', $country, 'Sofia', 'Main st 1', PickupPointKind::OFFICE);
    }

    public static function context(string $settlement = 'Sofia'): ShippingContext
    {
        return new ShippingContext('BG', $settlement, false, 'EUR', 5000);
    }
}
