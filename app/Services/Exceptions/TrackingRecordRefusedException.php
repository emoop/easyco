<?php

namespace App\Services\Exceptions;

use RuntimeException;

/**
 * App\Services\OrderTrackingRecorder refused a write: a fact about THIS order or THIS number, not a programming error (RuntimeException, like
 * OrderTransitionRefusedException). It carries the reason as a value and its own translated sentence, so a caller shows it as a refusal.
 */
final class TrackingRecordRefusedException extends RuntimeException
{
    /** The order's status does not allow this write (a set or a manual edit in delivered / cancelled / refunded). */
    public const STATUS_NOT_ALLOWED = 'status_not_allowed';

    /** A number (from any source) is not a TrackingNumber: letters, digits and hyphens, 4 to 64. */
    public const NUMBER_INVALID = 'number_invalid';

    /** SEC-5d: there is no acting staff member, or the one acting does not hold ORDER_MANAGE (fail closed). */
    public const NOT_PERMITTED = 'not_permitted';

    public const ORDER_NOT_FOUND = 'order_not_found';

    /** COUR-4c.1: a number typed by hand while the order's live waybill has its own (WaybillRules::manualNumberLocked). Raised by the manual entry, not by the recorder. */
    public const WAYBILL_LIVE = 'waybill_live';

    private function __construct(string $message, public readonly string $reason)
    {
        parent::__construct($message);
    }

    public static function statusNotAllowed(string $status): self
    {
        return new self(__('orders.tracking.refused.status_not_allowed', ['status' => __('orders.status_options.'.$status)]), self::STATUS_NOT_ALLOWED);
    }

    public static function numberInvalid(): self
    {
        return new self(__('orders.tracking.refused.number_invalid'), self::NUMBER_INVALID);
    }

    public static function notPermitted(): self
    {
        return new self(__('orders.tracking.refused.not_permitted'), self::NOT_PERMITTED);
    }

    public static function waybillLive(): self
    {
        return new self(__('shipments.block.manual_locked'), self::WAYBILL_LIVE);
    }

    public static function orderNotFound(string $orderId): self
    {
        return new self(__('orders.tracking.refused.order_not_found', ['id' => $orderId]), self::ORDER_NOT_FOUND);
    }
}
