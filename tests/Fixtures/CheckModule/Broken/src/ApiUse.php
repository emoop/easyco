<?php

namespace Tests\Fixtures\CheckModule\Broken\src;

use EasyCo\Pricing\DefaultCurrency;
use EasyCo\Shipping\Carrier\CourierCredentials;

/** api.class: DefaultCurrency is a class of the core that is not listed. api.member: CourierCredentials::value() and Money::decimalValue() are not listed. */
final class ApiUse
{
    public function currency(): string
    {
        return DefaultCurrency::class;
    }

    public function secret(CourierCredentials $credentials): ?string
    {
        return $credentials->value('password');
    }

    public function decimal(object $order): string
    {
        return $order->subtotal()->decimalValue();
    }
}
