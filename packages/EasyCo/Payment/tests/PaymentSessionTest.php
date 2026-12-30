<?php

namespace EasyCo\Payment\Tests;

use DateTimeImmutable;
use EasyCo\Payment\Enums\PaymentMode;
use EasyCo\Payment\Enums\PaymentSessionStatus;
use EasyCo\Payment\Enums\PaymentUnmatchedReason;
use EasyCo\Payment\PaymentSession;
use EasyCo\Pricing\Money;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** PAY-3: the life of one hosted payment page. */
final class PaymentSessionTest extends TestCase
{
    private const ULID = '01JGC0T6M3Q8S1V5X7Z9ABCDEF';

    private function eur(int $minor = 1000): Money
    {
        return Money::fromMinorUnits($minor, 'EUR');
    }

    private function at(string $time = '10:00:00'): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-30 '.$time);
    }

    private function in(string $state): PaymentSession
    {
        $session = PaymentSession::begin(self::ULID, '7', '3', 'card', PaymentMode::TEST, $this->eur(), $this->at());

        match ($state) {
            'creating' => null,
            'open' => $session->markOpen('cs_1', $this->at('11:00:00')),
            'expired before the answer' => $session->markExpired(),
            'expired' => [$session->markOpen('cs_1', $this->at('11:00:00')), $session->markExpired()],
            'paid' => [$session->markOpen('cs_1', $this->at('11:00:00')), $session->markPaid('cs_1', 'pi_1', $this->eur(), $this->at('10:30:00'))],
        };

        return $session;
    }

    public function test_a_new_session_is_creating_and_knows_nothing_of_the_provider(): void
    {
        $session = $this->in('creating');

        $this->assertSame(PaymentSessionStatus::CREATING, $session->status());
        $this->assertTrue($session->isLive());
        $this->assertSame([self::ULID, '7', '3', 'card', PaymentMode::TEST], [$session->publicId(), $session->paymentId(), $session->orderId(), $session->method(), $session->mode()]);
        $this->assertNull($session->providerSessionReference());
        $this->assertNull($session->expiresAt());
        $this->assertNull($session->paidAt());
    }

    /** @return array<string, array{string, bool, bool, bool}> state => may be opened, expired, paid */
    public static function moves(): array
    {
        return [
            'creating' => ['creating', true, true, true],
            'open' => ['open', false, true, true],
            'expired' => ['expired', false, false, true],
            'expired before the answer' => ['expired before the answer', false, false, true],
            'paid' => ['paid', false, false, false],
        ];
    }

    #[DataProvider('moves')]
    public function test_every_move_from_every_state(string $state, bool $open, bool $expire, bool $pay): void
    {
        foreach ([
            [$open, PaymentSessionStatus::OPEN, fn (PaymentSession $s) => $s->markOpen('cs_1', $this->at('11:00:00'))],
            [$expire, PaymentSessionStatus::EXPIRED, fn (PaymentSession $s) => $s->markExpired()],
            [$pay, PaymentSessionStatus::PAID, fn (PaymentSession $s) => $s->markPaid('cs_1', 'pi_1', $this->eur(), $this->at('10:30:00'))],
        ] as [$allowed, $target, $move]) {
            $session = $this->in($state);
            $before = clone $session;

            try {
                $move($session);
                $this->assertTrue($allowed, "{$state} -> {$target->value} must be refused");
                $this->assertSame($target, $session->status());
            } catch (LogicException $e) {
                $this->assertFalse($allowed, "{$state} -> {$target->value} must be allowed: ".$e->getMessage());
                $this->assertEquals($before, $session, 'a refused move changes nothing');
            }
        }
    }

    public function test_paid_holds_what_really_came_in_and_why_it_did_not_match(): void
    {
        $session = $this->in('expired before the answer');
        $session->markPaid('cs_9', 'pi_9', $this->eur(900), $this->at('12:00:00'), PaymentUnmatchedReason::AMOUNT_MISMATCH);

        $this->assertSame(['cs_9', 'pi_9', 900], [$session->providerSessionReference(), $session->providerPaymentReference(), $session->paidAmount()->minorValue()]);
        $this->assertEquals($this->at('12:00:00'), $session->paidAt());
        $this->assertSame(PaymentUnmatchedReason::AMOUNT_MISMATCH, $session->unmatchedReason());
        $this->assertSame(1000, $session->amount()->minorValue(), 'what was asked for does not change');
        $this->assertFalse($session->isLive());
        $this->assertNull($this->in('paid')->unmatchedReason());
    }

    public function test_the_money_of_another_provider_session_is_refused(): void
    {
        $this->expectException(LogicException::class);

        $this->in('open')->markPaid('cs_other', 'pi_1', $this->eur(), $this->at());
    }

    public function test_bad_values_are_refused(): void
    {
        foreach ([
            'a lower-case id' => fn () => PaymentSession::begin(strtolower(self::ULID), '7', '3', 'card', PaymentMode::TEST, $this->eur(), $this->at()),
            'not an id' => fn () => PaymentSession::begin('42', '7', '3', 'card', PaymentMode::TEST, $this->eur(), $this->at()),
            'no payment' => fn () => PaymentSession::begin(self::ULID, ' ', '3', 'card', PaymentMode::TEST, $this->eur(), $this->at()),
            'no amount' => fn () => PaymentSession::begin(self::ULID, '7', '3', 'card', PaymentMode::TEST, $this->eur(0), $this->at()),
            'a blank reference' => fn () => $this->in('creating')->markOpen(' ', $this->at()),
            'a long reference' => fn () => $this->in('open')->markPaid('cs_1', str_repeat('x', 256), $this->eur(), $this->at()),
            'nothing paid' => fn () => $this->in('open')->markPaid('cs_1', 'pi_1', $this->eur(0), $this->at()),
        ] as $case => $make) {
            try {
                $make();
                $this->fail("{$case} must be refused.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
