<?php

namespace EasyCo\CourierSpeedy;

use EasyCo\Shipping\Contracts\TrackingLink;

/**
 * Speedy's public tracking page for a waybill number (courier-integration-design.md §15.7).
 *
 * CONFIRMED BY THE OWNER, 2026-11-30: `https://www.speedy.bg/public/index.php/bg/track-shipment?shipmentNumber=<number>`. The number is
 * percent-encoded (rawurlencode), so a space or a slash can never change the address.
 */
final class SpeedyTrackingLink implements TrackingLink
{
    public const URL = 'https://www.speedy.bg/public/index.php/bg/track-shipment?shipmentNumber=';

    public function trackingUrl(string $number): ?string
    {
        return self::URL.rawurlencode($number);
    }
}
