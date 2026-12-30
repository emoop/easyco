<?php

namespace EasyCo\Payment\Tests;

use DateTimeImmutable;
use EasyCo\Payment\Enums\PaymentMode;
use EasyCo\Payment\Enums\PaymentStatus;
use EasyCo\Payment\Payment;
use EasyCo\Pricing\Money;

/** THE ONE way a test fixture gets a captured payment (PAY-3): through Payment::capture(), as production does. The package's tests and the app's share it. */
final class CapturedPayment
{
    public static function make(string $orderId, string $method, Money $amount, string $reference = 'ref-1', ?DateTimeImmutable $at = null): Payment
    {
        return self::capture(Payment::create($orderId, $method, $amount, PaymentStatus::PENDING), $reference, $at);
    }

    public static function capture(Payment $payment, string $reference = 'ref-1', ?DateTimeImmutable $at = null): Payment
    {
        $payment->capture($reference, PaymentMode::TEST, $at ?? new DateTimeImmutable('2026-09-28 10:00:00'));

        return $payment;
    }
}
