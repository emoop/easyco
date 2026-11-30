<?php

namespace App\Couriers;

/**
 * THE ONE HELPER that turns "an order's courier and its waybill number" into the courier's public tracking page (courier-integration-design.md §15.7).
 *
 * The courier is whatever the order stored (`orders.carrier_code`: the integrated courier's code, or an older display name): CourierDirectory maps it to an
 * INSTALLED courier or to nothing. No courier, no tracking page for it, or an unconfirmed pattern all give null, and the number is then shown as plain text.
 * Pure of credentials and of requests; the views escape the result.
 */
final class TrackingLinks
{
    public function __construct(private readonly CourierDirectory $couriers) {}

    /** The courier's CODE for what an order stored, or null when it is not an installed integrated courier. */
    public function courierCode(?string $stored): ?string
    {
        $code = $this->couriers->canonicalCode($stored);

        return is_string($code) && $code !== '' && $this->couriers->descriptor($code) !== null ? $code : null;
    }

    /** An absolute https URL, or null. */
    public function url(?string $storedCourier, ?string $number): ?string
    {
        $code = $this->courierCode($storedCourier);

        if ($code === null || $number === null || trim($number) === '') {
            return null;
        }

        return $this->couriers->trackingUrl($code, trim($number));
    }
}
