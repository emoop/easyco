<?php

namespace App\Couriers;

use Closure;
use EasyCo\Shipments\Contracts\ShipmentRepository;
use EasyCo\Shipments\Shipment;
use EasyCo\Shipping\Carrier\CarrierRegistration;
use EasyCo\Shipping\Carrier\CourierOption;
use Illuminate\Contracts\Container\Container;

/**
 * COUR-4c: THE owner of the courier questions about waybills (validation-architecture.md §3).
 *
 *   1. MAY A NEW WAYBILL BE CREATED for an order with this courier? `couriers.<code>.waybills` decides this and ONLY this (newWaybillCourier).
 *   2. WHAT MAY BE DONE WITH AN EXISTING ONE (print, look up, cancel)? The stored shipment's courier and that courier's gateway decide, never the mode
 *      (unavailableReason). Showing it needs neither.
 *   3. MAY STAFF TYPE A NUMBER OVER THE ORDER'S LIVE WAYBILL? Not while it has a number and is usable: cancel it first (manualNumberLocked). With no number yet, or
 *      a courier that is off or gone, typing stays open, or the order would be stuck. The mode does not matter. It guards the MANUAL entry only: the number the
 *      service records itself, and a module's OrderTrackingRecorder::record(), are not asked.
 *
 * No other class reads `waybillMode()` (WaybillRulesDoorTest). The order's status and payment rules stay with ShipmentService; who may act stays with the caller.
 */
final class WaybillRules
{
    /** The courier is installed but switched off. */
    public const COURIER_OFF = 'courier_off';

    /** Nothing can talk to the courier: not installed, or no voucher gateway bound (a removed module). */
    public const NO_GATEWAY = 'no_gateway';

    public function __construct(
        private readonly CourierDirectory $couriers,
        private readonly TrackingLinks $links,
        private readonly Container $container,
        private readonly ShipmentRepository $shipments,
    ) {}

    /**
     * Does the order's live waybill forbid a number typed by hand (see 3 above)?
     *
     * @param  (Closure(): ?Shipment)|null  $liveShipment  a page's own lookup, to DRAW with; null = read it now. A server refusal passes null.
     */
    public function manualNumberLocked(string $orderId, ?Closure $liveShipment = null): bool
    {
        $live = $liveShipment === null ? $this->shipments->findLiveByOrderId($orderId) : $liveShipment();

        return $live !== null && ($live->trackingNumber() ?? '') !== '' && $this->unavailableReason($live->carrierCode()) === null;
    }

    /** The courier's code when a NEW waybill may be created for what the order stored (one-click mode and a voucher gateway), else null. */
    public function newWaybillCourier(?string $storedCourier): ?string
    {
        $code = $this->links->courierCode($storedCourier);

        if ($code === null || $this->couriers->waybillMode($code) !== CourierOption::WAYBILLS_ONE_CLICK || ! $this->hasVouchers($code)) {
            return null;
        }

        return $code;
    }

    /** Why an existing waybill of this courier (the SHIPMENT's code) cannot be printed, looked up or cancelled now (COURIER_OFF, NO_GATEWAY), or null. */
    public function unavailableReason(string $shipmentCourier): ?string
    {
        if ($this->couriers->descriptor($shipmentCourier) === null) {
            return self::NO_GATEWAY;
        }

        if (! $this->couriers->isEnabled($shipmentCourier)) {
            return self::COURIER_OFF;
        }

        return $this->hasVouchers($shipmentCourier) ? null : self::NO_GATEWAY;
    }

    private function hasVouchers(string $code): bool
    {
        return $this->container->bound(CarrierRegistration::vouchersKey($code));
    }
}
