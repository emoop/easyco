<?php

namespace EasyCo\Shipping\Contracts;

/**
 * The public tracking page of a courier (courier-integration-design.md §15.7). Bound as `shipping.carrier.<code>.tracking`
 * (CarrierRegistration::trackingKey()). PURE: no credentials, no request, no setting, so it works for a waybill number typed by hand and for a
 * courier that has no shipment gateway. Null = this courier has no confirmed public page (the number is then shown as plain text).
 */
interface TrackingLink
{
    /** An absolute https URL for the number (the number percent-encoded), or null when the courier's page pattern is not confirmed. */
    public function trackingUrl(string $number): ?string;
}
