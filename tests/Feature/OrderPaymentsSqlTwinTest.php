<?php

namespace Tests\Feature;

use App\Orders\OrderPayments;
use App\Services\OrderAdminReader;
use DateTimeImmutable;
use EasyCo\Order\Enums\OrderStatus;
use EasyCo\Payment\Contracts\PaymentRepository;
use EasyCo\Payment\Enums\PaymentStatus;
use EasyCo\Payment\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsRefundableOrders;
use Tests\TestCase;

/** PAY-1: OrderPayments (PHP) and its SQL twin in OrderAdminReader pick the same row, for every state a row can be in. */
class OrderPaymentsSqlTwinTest extends TestCase
{
    use BuildsRefundableOrders;
    use RefreshDatabase;

    /** one method name per row of a case, so the picked row can be told apart by its method */
    private const CASES = [
        'no payment' => [],
        'unanswered' => ['unanswered'],
        'pending' => ['pending'],
        'confirmed' => ['confirmed'],
        'captured' => ['captured'],
        'failed' => ['failed'],
        'voided' => ['voided'],
        'failed, then unanswered' => ['failed', 'unanswered'],
        'failed, then pending' => ['failed', 'pending'],
        'pending, then failed' => ['pending', 'failed'],
        'confirmed, then pending' => ['confirmed', 'pending'],
        'captured, then pending' => ['captured', 'pending'],
        'voided, then pending' => ['voided', 'pending'],
        'pending, then voided' => ['pending', 'voided'],
        'all voided' => ['voided', 'voided'],
    ];

    public function test_both_pick_the_same_row_for_every_case(): void
    {
        $at = new DateTimeImmutable('2026-09-28 10:00:00');
        $orders = [];

        foreach (self::CASES as $case => $states) {
            $orderId = $this->refundableOrder([['quantity' => 1, 'unit' => 1000]], status: OrderStatus::PLACED, settle: false)['orderId'];
            $orders[$case] = $orderId;

            foreach ($states as $i => $state) {
                $payment = Payment::create($orderId, "method_{$i}", $this->eur(1000), match ($state) {
                    'captured' => PaymentStatus::CAPTURED,
                    default => PaymentStatus::PENDING,
                });

                if ($state !== 'unanswered') {
                    $status = match ($state) {
                        'captured' => PaymentStatus::CAPTURED,
                        'failed' => PaymentStatus::FAILED,
                        default => PaymentStatus::PENDING,
                    };
                    // an older row is given a LATER attempt time: the time must take no part
                    $payment->recordAttemptResult($status, null, null, $at->modify('-'.$i.' hours'));
                }

                $state === 'confirmed' && $payment->confirm($at);
                $state === 'voided' && $payment->void($at);
                app(PaymentRepository::class)->save($payment);
            }
        }

        $methods = OrderAdminReader::paymentMethodsOf(array_values($orders));

        foreach ($orders as $case => $orderId) {
            $payments = app(PaymentRepository::class)->findByOrderId($orderId);
            $current = OrderPayments::current($payments);

            $this->assertSame(OrderPayments::named($payments)?->method(), $methods[$orderId] ?? null, "{$case}: the method of many orders");

            foreach (['method_0', 'method_1'] as $method) {
                $matches = app(OrderAdminReader::class)
                    ->applyLatestPaymentMethodFilter(\EasyCo\Order\Persistence\Eloquent\OrderModel::query(), $method)
                    ->whereKey($orderId)
                    ->exists();

                $this->assertSame($current?->method() === $method, $matches, "{$case}: the list filter for {$method}");
            }

            $this->app->forgetScopedInstances();
            $this->assertSame($current?->id(), app(OrderAdminReader::class)->forOrder($orderId)->latestPayment?->id(), "{$case}: the order page");
        }

        $this->assertSame(count(self::CASES), DB::table('orders')->count());
    }
}
