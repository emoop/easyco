<?php

namespace App\Orders;

use EasyCo\Order\Enums\OrderStatus;
use EasyCo\Payment\Enums\PaymentStatus;
use EasyCo\Payment\Payment;
use EasyCo\Pricing\Money;

/**
 * THE one door for «what does the customer still have to pay», as SHOWN to the customer: the PAYMENT's amount, never
 * Order::total() (after a return of an unpaid order the two differ). Null = ask for nothing.
 *
 * It decides only what is shown. What a waybill collects is App\Shipments\ShipmentRequestAssembler::codMinor(), with its own
 * refusals.
 */
final class AmountDue
{
    /** @param ?Payment $current OrderPayments::current() of the order's payments */
    public static function of(OrderStatus $status, ?Payment $current): ?Money
    {
        if ($status === OrderStatus::CANCELLED || $status === OrderStatus::REFUNDED || $current === null) {
            return null;
        }

        if ($current->isSettled() || $current->isVoided() || $current->status() === PaymentStatus::FAILED || $current->attemptedAt() === null) {
            return null;
        }

        return $current->amount();
    }
}
