<?php

namespace EasyCo\CourierEcont;

use EasyCo\Shipping\Contracts\CheckoutMap;

/**
 * Econt's office locator (verified 2026-12-04). `shopUrl` makes it show «Избери офис», which posts `{office: {code, …}}`; `code` is our
 * reference. `officeType` preselects offices or econtomats (the visitor can change it; the lookup refuses a wrong kind).
 */
final class EcontCheckoutMap implements CheckoutMap
{
    public function origin(): string
    {
        return 'https://officelocator.econt.com';
    }

    public function url(array $context): string
    {
        $query = ['shopUrl' => $context['shopUrl'], 'lang' => 'bg', 'officeType' => $context['kind'] === 'locker' ? 'aps' : 'office'];

        if ($context['settlement'] !== null) {
            $query['city'] = $context['settlement'];
        }

        return $this->origin().'/?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }
}
