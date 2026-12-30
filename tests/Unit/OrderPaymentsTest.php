<?php

namespace Tests\Unit;

use App\Orders\AmountDue;
use App\Orders\OrderPayments;
use DateTimeImmutable;
use EasyCo\Order\Enums\OrderStatus;
use EasyCo\Payment\Enums\PaymentStatus;
use EasyCo\Payment\Payment;
use EasyCo\Pricing\Money;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** PAY-1: which of an order's payment rows is current, and what the customer is shown as owed. */
class OrderPaymentsTest extends TestCase
{
    private static function payment(int $id, string $state, int $minor = 1000): Payment
    {
        $at = new DateTimeImmutable('2026-09-28 10:00:00');
        [$status, $attempted, $confirmed, $voided] = match ($state) {
            'unanswered' => [PaymentStatus::PENDING, null, null, null],
            'pending' => [PaymentStatus::PENDING, $at, null, null],
            'confirmed' => [PaymentStatus::PENDING, $at, $at, null],
            'captured' => [PaymentStatus::CAPTURED, $at, null, null],
            'failed' => [PaymentStatus::FAILED, $at, null, null],
            'voided' => [PaymentStatus::PENDING, $at, null, $at],
        };

        return Payment::reconstituteFromStorage(
            (string) $id, '1', 'bank_transfer', Money::fromMinorUnits($minor, 'EUR'), $status, null, null, $attempted, $confirmed, $voided,
        );
    }

    private static function idOf(?Payment $payment): ?string
    {
        return $payment?->id();
    }

    public function test_no_rows(): void
    {
        $this->assertNull(OrderPayments::current([]));
        $this->assertNull(OrderPayments::settled([]));
        $this->assertNull(OrderPayments::newest([]));
        $this->assertNull(OrderPayments::named([]));
        $this->assertSame([], OrderPayments::open([]));
    }

    public function test_newest_is_the_highest_id_as_a_number_in_any_list_order(): void
    {
        $nine = self::payment(9, 'pending');
        $ten = self::payment(10, 'pending');

        foreach ([[$nine, $ten], [$ten, $nine]] as $list) {
            $this->assertSame('10', self::idOf(OrderPayments::current($list)));
            $this->assertSame('10', self::idOf(OrderPayments::newest($list)));
        }
    }

    public function test_an_unanswered_row_after_a_failed_one_is_the_current_one(): void
    {
        $this->assertSame('2', self::idOf(OrderPayments::current([self::payment(1, 'failed'), self::payment(2, 'unanswered')])));
    }

    public function test_the_settled_row_wins_over_a_newer_one(): void
    {
        foreach (['confirmed', 'captured'] as $state) {
            $list = [self::payment(1, $state), self::payment(2, 'pending')];

            $this->assertSame('1', self::idOf(OrderPayments::current($list)), $state);
            $this->assertSame('1', self::idOf(OrderPayments::settled($list)), $state);
        }
    }

    public function test_a_voided_row_is_never_current_and_is_named_only_when_every_row_is_voided(): void
    {
        $this->assertSame('1', self::idOf(OrderPayments::current([self::payment(1, 'pending'), self::payment(2, 'voided')])));

        $all = [self::payment(1, 'voided'), self::payment(2, 'voided')];
        $this->assertNull(OrderPayments::current($all));
        $this->assertNull(OrderPayments::settled($all));
        $this->assertSame('2', self::idOf(OrderPayments::newest($all)));
        $this->assertSame('2', self::idOf(OrderPayments::named($all)));
    }

    public function test_open_is_what_can_still_be_confirmed(): void
    {
        $list = [];

        foreach (['unanswered', 'pending', 'confirmed', 'captured', 'failed', 'voided'] as $i => $state) {
            $list[] = self::payment($i + 1, $state);
        }

        $this->assertSame(['2'], array_map(self::idOf(...), OrderPayments::open($list)));
    }

    /** @return iterable<string, array{OrderStatus, ?string, ?int}> */
    public static function amounts(): iterable
    {
        yield 'an answered pending payment' => [OrderStatus::PLACED, 'pending', 1000];
        yield 'shipped, still pending' => [OrderStatus::SHIPPED, 'pending', 1000];
        yield 'delivered, still pending' => [OrderStatus::DELIVERED, 'pending', 1000];
        yield 'cancelled' => [OrderStatus::CANCELLED, 'pending', null];
        yield 'refunded' => [OrderStatus::REFUNDED, 'pending', null];
        yield 'no payment' => [OrderStatus::PLACED, null, null];
        yield 'received' => [OrderStatus::PLACED, 'confirmed', null];
        yield 'captured' => [OrderStatus::PLACED, 'captured', null];
        yield 'voided' => [OrderStatus::PLACED, 'voided', null];
        yield 'failed' => [OrderStatus::PLACED, 'failed', null];
        yield 'never answered' => [OrderStatus::PLACED, 'unanswered', null];
    }

    #[DataProvider('amounts')]
    public function test_the_amount_due(OrderStatus $status, ?string $state, ?int $expected): void
    {
        $this->assertSame($expected, AmountDue::of($status, $state === null ? null : self::payment(1, $state))?->minorValue());
    }
}
