<?php

namespace EasyCo\CourierEcont;

use EasyCo\Shipping\Contracts\TrackingLink;

/**
 * Econt's public tracking page for a waybill number (courier-integration-design.md §15.7).
 *
 * CONFIRMED BY THE OWNER, 2026-11-30: `https://www.econt.com/services/track-shipment/<number>`. The number is percent-encoded (rawurlencode), so a
 * space or a slash can never change the address.
 */
final class EcontTrackingLink implements TrackingLink
{
    public const URL = 'https://www.econt.com/services/track-shipment/';

    public function trackingUrl(string $number): ?string
    {
        return self::URL.rawurlencode($number);
    }
}
