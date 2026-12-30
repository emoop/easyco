<?php

namespace App\Services\Exceptions;

use RuntimeException;

/**
 * PAY-2: something tried to settle, or to charge again, a payment only its online provider can speak for (or one of a method
 * nothing describes). Thrown before any write. The message is a translated sentence, safe to show to staff.
 */
final class PaymentNotSettleableByStaffException extends RuntimeException
{
    public function __construct(public readonly string $method)
    {
        parent::__construct(__('orders.refunds.online_payment_locked'));
    }
}
