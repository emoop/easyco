<?php

namespace EasyCo\CourierSpeedy;

use EasyCo\Shipping\Contracts\CheckoutMap;

/**
 * Speedy's office locator widget v3 (verified 2026-12-04): unlike v2 it filters by `officeType` (OFFICE / APT) and opens at `siteID`. The
 * button `selectOfficeButtonCaption` in a marker's window posts the office object; its numeric `id` is our reference.
 */
final class SpeedyCheckoutMap implements CheckoutMap
{
    public function origin(): string
    {
        return 'https://services.speedy.bg';
    }

    public function url(array $context): string
    {
        $query = ['lang' => 'bg', 'showAddressForm' => '0', 'showOfficesList' => '1', 'officeType' => $context['kind'] === 'locker' ? 'APT' : 'OFFICE'];

        if ($context['settlementRef'] !== null) {
            $query['siteID'] = $context['settlementRef'];
        }

        $query['selectOfficeButtonCaption'] = $context['selectCaption'];

        return $this->origin().'/office_locator_widget_v3/office_locator.php?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }
}
