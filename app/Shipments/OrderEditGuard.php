<?php

namespace App\Shipments;

use App\Services\Exceptions\OrderEditBlockedByVoucherException;
use Closure;
use EasyCo\Order\Enums\OrderStatus;
use EasyCo\Shipments\Contracts\ShipmentRepository;
use EasyCo\Shipments\Shipment;

/**
 * COUR-3a.6 part D (courier-integration-design.md §15.16): the one rule «no order edit while a voucher is live».
 *
 * An edit is REFUSED when the order has a LIVE shipment (the aggregate's own `isLive()`: requesting, created, unknown, cancel_requested) AND its status is
 * `confirmed` or `shipped`. `delivered` is never refused by this guard (a delivered, partly returned order must stay editable whatever its voucher says);
 * `failed`, `cancelled` and "no shipment" are not live, so they are never refused either. The guard lives in app/ because the Order package must not know
 * shipments exist (rule 9); OrderEditor::apply() calls it, and the order page asks it to decide whether to offer the edit action.
 */
final class OrderEditGuard
{
    /** The statuses in which a live voucher blocks an edit. */
    private const BLOCKING_STATUSES = [OrderStatus::CONFIRMED, OrderStatus::SHIPPED];

    public function __construct(private readonly ShipmentRepository $shipments) {}

    /** @param  (Closure(): ?Shipment)|null  $liveShipment  a page's own lookup, to DRAW with; assertAllowed() always reads now. */
    public function blocks(string $orderId, OrderStatus $status, ?Closure $liveShipment = null): bool
    {
        return in_array($status, self::BLOCKING_STATUSES, true)
            && ($liveShipment === null ? $this->shipments->findLiveByOrderId($orderId) : $liveShipment()) !== null;
    }

    /** @throws OrderEditBlockedByVoucherException */
    public function assertAllowed(string $orderId, OrderStatus $status): void
    {
        if ($this->blocks($orderId, $status)) {
            throw OrderEditBlockedByVoucherException::forOrder($orderId);
        }
    }
}
