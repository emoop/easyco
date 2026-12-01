<?php

namespace EasyCo\Shipping\Contracts;

use EasyCo\Shipping\Carrier\CourierCredentials;
use EasyCo\Shipping\Carrier\ShipmentOutcome;
use EasyCo\Shipping\Carrier\ShipmentRequest;

/**
 * What the shipments service (app/) needs from a courier that issues vouchers (courier-integration-design.md §15.4, COUR-3a.4): every call returns a
 * CLOSED ShipmentOutcome (never a courier's text, a body, a URL or a token) and none throws for a courier or network problem. Bound as
 * `shipping.carrier.<code>.vouchers` (CarrierRegistration::vouchersKey()).
 *
 * It sits NEXT TO the older ShipmentGateway (exceptions, one method per verb, built before the lost-answer problem was designed); nothing implements that
 * one. A gateway never retries a create or a cancel itself, apart from the one 401 token refresh.
 *
 * `$prefix` is the merchant's order-number prefix AS STORED WITH THE SHIPMENT, never the current setting: a later change of the setting must not
 * break an old shipment's lookup or label.
 */
interface ShipmentVoucherGateway
{
    /** A WRITE: sent once. */
    public function create(ShipmentRequest $request, CourierCredentials $credentials): ShipmentOutcome;

    /** A READ by OUR reference: `ok` with the parcel ids the courier holds for it (empty = none, cancelled ones left out). */
    public function findByReference(string $reference, CourierCredentials $credentials, ?string $prefix = null): ShipmentOutcome;

    /** Cancels ONE parcel (a WRITE; cancelling a cancelled parcel is a harmless success). */
    public function cancel(string $parcelId, CourierCredentials $credentials): ShipmentOutcome;

    /** The label of ONE parcel; `pdf` or `zpl`. A READ. */
    public function label(string $parcelId, CourierCredentials $credentials, string $format = 'pdf'): ShipmentOutcome;

    /** The labels of ALL parcels of one request, by OUR reference. A READ. */
    public function labelForReference(string $reference, CourierCredentials $credentials, string $format = 'pdf', ?string $prefix = null): ShipmentOutcome;
}
