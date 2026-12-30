<?php

namespace EasyCo\Payment\Tests;

use DateTimeImmutable;
use EasyCo\Payment\Enums\PaymentMode;
use EasyCo\Payment\Enums\PaymentStatus;
use EasyCo\Payment\Payment;
use EasyCo\Pricing\Money;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;

/** PAY-3: Payment::capture(), the only way to CAPTURED, and settledAt(). */
final class PaymentCaptureTest extends TestCase
{
    private function unanswered(): Payment
    {
        return Payment::create('order-1', 'card', Money::fromMinorUnits(1000, 'EUR'), PaymentStatus::PENDING);
    }

    private function answered(): Payment
    {
        $payment = $this->unanswered();
        $payment->recordAttemptResult(PaymentStatus::PENDING, null, null, new DateTimeImmutable('2026-12-30 10:00:00'));

        return $payment;
    }

    public function test_an_answered_pending_payment_is_captured(): void
    {
        $payment = $this->answered();
        $at = new DateTimeImmutable('2026-12-30 10:05:00');

        $payment->capture('pi_1', PaymentMode::LIVE, $at);

        $this->assertSame(PaymentStatus::CAPTURED, $payment->status());
        $this->assertSame('pi_1', $payment->providerReference());
        $this->assertSame(PaymentMode::LIVE, $payment->providerMode());
        $this->assertSame($at, $payment->capturedAt());
        $this->assertEquals(new DateTimeImmutable('2026-12-30 10:00:00'), $payment->attemptedAt(), 'the answer keeps its own moment');
        $this->assertNull($payment->confirmedAt());
        $this->assertTrue($payment->isSettled());
        $this->assertFalse($payment->isConfirmable());
        $this->assertSame(1000, $payment->settledAmount()->minorValue());
    }

    public function test_an_unanswered_payment_is_captured_and_counts_as_answered_then(): void
    {
        $payment = $this->unanswered();
        $at = new DateTimeImmutable('2026-12-30 10:05:00');

        $payment->capture('pi_1', PaymentMode::TEST, $at);

        $this->assertSame($at, $payment->attemptedAt());
        $this->assertTrue($payment->isSettled());
    }

    public function test_captured_failed_confirmed_and_voided_payments_are_refused_and_unchanged(): void
    {
        $captured = $this->answered();
        $captured->capture('pi_0', PaymentMode::TEST, new DateTimeImmutable('2026-12-30 10:01:00'));
        $failed = $this->unanswered();
        $failed->recordAttemptResult(PaymentStatus::FAILED, null, 'declined', new DateTimeImmutable('2026-12-30 10:00:00'));
        $confirmed = $this->answered();
        $confirmed->confirm(new DateTimeImmutable('2026-12-30 10:01:00'));
        $voided = $this->answered();
        $voided->void(new DateTimeImmutable('2026-12-30 10:01:00'));

        foreach (['captured' => $captured, 'failed' => $failed, 'confirmed' => $confirmed, 'voided' => $voided] as $state => $payment) {
            $before = clone $payment;

            try {
                $payment->capture('pi_1', PaymentMode::TEST, new DateTimeImmutable('2026-12-30 10:05:00'));
                $this->fail("a {$state} payment must refuse a capture.");
            } catch (LogicException $e) {
                $this->assertNotInstanceOf(InvalidArgumentException::class, $e, $state);
            }

            $this->assertEquals($before, $payment, $state);
        }
    }

    public function test_the_reference_is_not_blank_and_fits_its_column(): void
    {
        foreach (['', "  \n", str_repeat('x', 256)] as $reference) {
            try {
                $this->answered()->capture($reference, PaymentMode::TEST, new DateTimeImmutable);
                $this->fail('a bad reference must be refused.');
            } catch (InvalidArgumentException) {
            }
        }

        $payment = $this->answered();
        $payment->capture(str_repeat('x', 255), PaymentMode::TEST, new DateTimeImmutable);
        $this->assertTrue($payment->isSettled());
    }

    public function test_settled_at_is_when_it_was_paid_whoever_recorded_it(): void
    {
        $captured = $this->answered();
        $this->assertNull($captured->settledAt(), 'answered is not paid');
        $captured->capture('pi_1', PaymentMode::TEST, new DateTimeImmutable('2026-12-30 10:05:00'));
        $this->assertSame($captured->capturedAt(), $captured->settledAt());

        $confirmed = $this->answered();
        $confirmed->confirm(new DateTimeImmutable('2026-12-30 11:00:00'));
        $this->assertSame($confirmed->confirmedAt(), $confirmed->settledAt());

        $voided = $this->answered();
        $voided->void(new DateTimeImmutable('2026-12-30 11:00:00'));
        $this->assertNull($voided->settledAt());
    }
}
