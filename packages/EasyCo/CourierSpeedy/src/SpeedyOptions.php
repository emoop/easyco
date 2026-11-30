<?php

namespace EasyCo\CourierSpeedy;

use EasyCo\Shipping\Carrier\CourierOption;
use EasyCo\Shipping\Contracts\CourierOptions;

/**
 * What Speedy lets the merchant choose (courier-integration-design.md §15.6, COUR-3a.1): who creates the waybill, and who issues the receipt of a
 * cash-on-delivery parcel. Stored and shown only; nothing is sent to Speedy because of them yet.
 */
final class SpeedyOptions implements CourierOptions
{
    public function options(): array
    {
        return [CourierOption::waybills(), CourierOption::codAccounting('courier_receipt')];
    }
}
