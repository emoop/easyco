<?php

namespace EasyCo\CourierBoxNow;

use EasyCo\Shipping\Contracts\TrackingLink;

/**
 * BOX NOW's public tracking page for a waybill number (courier-integration-design.md §15.7).
 *
 * CONFIRMED BY THE OWNER, 2026-11-30: `https://boxnow.bg/?track=<number>`. The number is percent-encoded (rawurlencode), so a space or a slash can
 * never change the address. Whether the first parcel id the API returns is the number that page takes stays to verify (BN-10).
 */
final class BoxNowTrackingLink implements TrackingLink
{
    public const URL = 'https://boxnow.bg/?track=';

    public function trackingUrl(string $number): ?string
    {
        return self::URL.rawurlencode($number);
    }
}
