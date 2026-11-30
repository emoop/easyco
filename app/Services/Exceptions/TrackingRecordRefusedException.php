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

    /** A hand-typed number does not match [A-Za-z0-9-]{4,40}. */
    public const NUMBER_INVALID = 'number_invalid';

    public const ORDER_NOT_FOUND = 'order_not_found';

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

    public static function orderNotFound(string $orderId): self
    {
        return new self(__('orders.tracking.refused.order_not_found', ['id' => $orderId]), self::ORDER_NOT_FOUND);
    }
}
