<?php

namespace EasyCo\Order\Contracts;

/**
 * The phone identity key of an order's phone (VAL-3). The key of a phone needs the library that reads numbers and the country the order is DELIVERED to,
 * neither of which a pure-PHP package has: the app binds the real reader (`App\Services\PhoneKeys`); the package's own default
 * (`StoredPhoneKeyReader`) keys a value as it is stored (E.164 as itself, anything else as an unverified phone).
 */
interface PhoneKeyReader
{
    /** @param  string|null  $deliveryCountry  the order's delivery country (ISO 3166-1 alpha-2), the one a national number is read in */
    public function key(?string $phone, ?string $deliveryCountry): ?string;
}
