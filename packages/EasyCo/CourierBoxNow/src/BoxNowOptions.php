<?php

namespace EasyCo\CourierBoxNow;

use EasyCo\Shipping\Carrier\CourierOption;
use EasyCo\Shipping\Contracts\CourierOptions;

/**
 * What BOX NOW lets the merchant choose (courier-integration-design.md §15.6, COUR-3a.1): who creates the waybill, and who issues the receipt of a
 * cash-on-delivery parcel. Stored and shown only; nothing is sent to BOX NOW because of them yet.
 */
final class BoxNowOptions implements CourierOptions
{
    public function options(): array
    {
        return [CourierOption::waybills(), CourierOption::codAccounting('merchant_receipt'), CourierOption::orderNumberPrefix()];
    }
}
