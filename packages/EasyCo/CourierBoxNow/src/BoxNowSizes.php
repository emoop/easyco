<?php

namespace EasyCo\CourierBoxNow;

use EasyCo\Shipping\Contracts\ParcelSizes;

/** BOX NOW's three compartment sizes (the `compartmentSize` of a parcel): 1 small, 2 medium, 3 large. The dimensions are not published in the API, so none are claimed here. */
final class BoxNowSizes implements ParcelSizes
{
    public function sizeCodes(): array
    {
        return ['1', '2', '3'];
    }
}
