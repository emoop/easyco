<?php

namespace App\Orders;

use EasyCo\Payment\Payment;

/**
 * THE one door for «which of the order's payment rows». An order can hold several: an edit, a delivery change or a return of
 * an unpaid order voids the payment row and issues a new one. Pure: the rows come from
 * PaymentRepository::findByOrderId(), no query of its own, and no answer depends on the order of the list.
 *
 * «Newest» is the highest id, compared as a number. attempted_at takes no part: an attempt that was never answered has none.
 *
 * The SQL twin of current() - for a list query that cannot load the rows - is in ONE place,
 * App\Services\OrderAdminReader::latestPaymentColumnSubquery().
 */
final class OrderPayments
{
    /** The settled payment if there is one, else the newest not voided one, else null. @param list<Payment> $payments */
    public static function current(array $payments): ?Payment
    {
        return self::settled($payments)
            ?? self::newest(array_values(array_filter($payments, static fn (Payment $payment): bool => ! $payment->isVoided())));
    }

    /** The settled, not voided payment, or null. @param list<Payment> $payments */
    public static function settled(array $payments): ?Payment
    {
        foreach ($payments as $payment) {
            if ($payment->isSettled() && ! $payment->isVoided()) {
                return $payment;
            }
        }

        return null;
    }

    /** The row with the highest id, voided ones included, or null. @param list<Payment> $payments */
    public static function newest(array $payments): ?Payment
    {
        $newest = null;

        foreach ($payments as $payment) {
            if ($newest === null || (int) $payment->id() > (int) $newest->id()) {
                $newest = $payment;
            }
        }

        return $newest;
    }

    /**
     * current(), or - when every row is voided - the newest one: for naming the payment method only, never for an amount.
     *
     * @param list<Payment> $payments
     */
    public static function named(array $payments): ?Payment
    {
        return self::current($payments) ?? self::newest($payments);
    }

    /** The payments that can still be confirmed (Payment::isConfirmable()). @param list<Payment> $payments @return list<Payment> */
    public static function open(array $payments): array
    {
        return array_values(array_filter($payments, static fn (Payment $payment): bool => $payment->isConfirmable()));
    }
}
