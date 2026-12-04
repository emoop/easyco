<?php

namespace EasyCo\CourierBoxNow;

use EasyCo\Shipping\Contracts\CheckoutMap;

/**
 * BOX NOW's global widget (verified 2026-12-04). It posts `{boxnowLockerId, boxnowCountry, …}` when a locker is tapped, and `{boxnowClose}`.
 * NEVER `autoselect=no`: with it the iframe widget shows its own buttons and posts NO selection. `partnerId` only when the merchant has one.
 */
final class BoxNowCheckoutMap implements CheckoutMap
{
    public function origin(): string
    {
        return 'https://map.boxnow.gr';
    }

    public function url(array $context): string
    {
        $query = ['countryCode' => 'bg', 'language' => 'bg'];

        // with a postcode the map opens there; without one it may ask for the visitor's position
        $query += $context['postcode'] === null ? ['gps' => 'yes'] : ['gps' => 'no', 'zip' => $context['postcode']];

        if (($context['values']['partner_id'] ?? '') !== '') {
            $query['partnerId'] = $context['values']['partner_id'];
        }

        return $this->origin().'/iframe.html?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }
}
