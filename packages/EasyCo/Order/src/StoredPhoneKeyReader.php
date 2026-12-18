<?php

namespace EasyCo\Order;

use EasyCo\Order\Contracts\PhoneKeyReader;
use EasyCo\Values\PhoneKey;

/** The package's default PhoneKeyReader: no library, no country, the key of the value as it is stored (PhoneKey::forStored). The app replaces it with the real reader. */
final class StoredPhoneKeyReader implements PhoneKeyReader
{
    public function key(?string $phone, ?string $deliveryCountry): ?string
    {
        return PhoneKey::forStored($phone);
    }
}
