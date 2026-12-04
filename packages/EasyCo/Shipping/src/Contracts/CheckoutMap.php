<?php

namespace EasyCo\Shipping\Contracts;

/**
 * The courier's OWN office / locker map, shown in an iframe by the checkout (courier-integration-design.md §4.4, COUR-2b). Bound as
 * `shipping.carrier.<code>.map` (CarrierRegistration::mapKey()). PURE: no request, no setting, no framework: it only writes a URL from what
 * it is given. The origin is the EXACT origin the map posts its selection from (and the CSP `frame-src` source); how the message is read is
 * the storefront script's part (resources/js/storefront-courier-map.js).
 */
interface CheckoutMap
{
    /** `https://host`, no path, no trailing slash. */
    public function origin(): string;

    /**
     * @param  array{kind: string, settlement: ?string, postcode: ?string, settlementRef: ?string, shopUrl: string, selectCaption: string, values: array<string, string>}  $context
     *   kind `office` | `locker`; settlementRef is the courier's own id of the place; values are the courier's non-secret settings
     */
    public function url(array $context): string;
}
