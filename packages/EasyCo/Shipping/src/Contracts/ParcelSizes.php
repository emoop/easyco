<?php

namespace EasyCo\Shipping\Contracts;

/**
 * The compartment / parcel sizes a courier's voucher can be created for (COUR-3a.5), bound as `shipping.carrier.<code>.sizes`
 * (CarrierRegistration::sizesKey()). The courier's own codes, in the order a person should see them (smallest first). The package holds no wording:
 * the application shows each one under the lang key `shipments.sizes.<courier>.<code>`. There is no default and no "recommended" size.
 */
interface ParcelSizes
{
    /** @return list<string> the courier's own size codes, smallest first (BOX NOW: "1", "2", "3") */
    public function sizeCodes(): array;
}
