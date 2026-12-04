<?php

namespace App\Orders;

use App\Enums\OrderEventType;
use App\Services\PriceDisplayFormatter;
use EasyCo\Order\Enums\OrderStatus;
use EasyCo\Payment\Contracts\PaymentRefundRepository;
use EasyCo\Payment\Contracts\PaymentRepository;
use EasyCo\Payment\Payment;
use EasyCo\Pricing\Money;
use Illuminate\Support\Facades\DB;

/**
 * «Клиентът дължи / Връщаме» of a PAID order whose delivery was changed (order-delivery-edit-design.md §C, COUR-2c stage 4b). Computed on
 * every read, never stored; it moves no money.
 *
 * Two amounts of the settled payment, which differ only after an accepted bank mismatch (§H 3, refined 2026-12-04): what was EXPECTED
 * (amount()) and what it was SETTLED for (settledAmount()). R = the refunds counting against that payment, owed ones included (what
 * RefundCapGuard counts). T = the order's total.
 *
 * owes:   P_owes = max(expected, settled). T > P_owes: the customer owes T - P_owes. A forgiven shortfall is never asked again, and an
 *         over-transfer already paid is never asked again.
 * return: P_ret = min(expected, settled). P_ret - R > T: we return P_ret - R - T. We never return money we did not receive, and an
 *         accepted over-transfer was kept.
 * Otherwise nothing.
 */
final class OrderDeliveryBalance
{
    public const OWES = 'owes';

    public const RETURN_ = 'return';

    public function __construct(
        private readonly PaymentRepository $payments,
        private readonly PaymentRefundRepository $refunds,
        private readonly PriceDisplayFormatter $formatter,
    ) {}

    /** @param list<Payment> $payments an order's payments */
    public static function settledPayment(array $payments): ?Payment
    {
        foreach ($payments as $payment) {
            if ($payment->isSettled() && ! $payment->isVoided()) {
                return $payment;
            }
        }

        return null;
    }

    /**
     * The rule alone, for a settled payment and a total.
     *
     * @return array{kind: string, amount: Money}|null
     */
    public function against(Payment $settled, Money $total): ?array
    {
        $expected = $settled->amount();
        $received = $settled->settledAmount();
        $short = $expected->subtract($received)->isPositive();
        $higher = $short ? $expected : $received;
        $lower = $short ? $received : $expected;

        if ($total->subtract($higher)->isPositive()) {
            return ['kind' => self::OWES, 'amount' => $total->subtract($higher)];
        }

        $over = $lower->subtract($this->refunds->sumCountingForPayment((string) $settled->id(), $expected->currency()->code()))->subtract($total);

        return $over->isPositive() ? ['kind' => self::RETURN_, 'amount' => $over] : null;
    }

    /**
     * What an order's page shows: nothing for a cancelled or refunded order, an unpaid one, or one whose delivery was never changed.
     * A caller that already holds the order's payments, or knows from its history whether the delivery was changed, passes them: nothing
     * is then read twice. Only a null is read here, and the history only after a settled payment was found.
     *
     * @param  ?list<Payment>  $payments  the order's payments
     * @return array{kind: string, amount: Money}|null
     */
    public function forOrder(string $orderId, OrderStatus $status, Money $total, ?array $payments = null, ?bool $deliveryChanged = null): ?array
    {
        if ($status === OrderStatus::CANCELLED || $status === OrderStatus::REFUNDED) {
            return null;
        }

        $settled = self::settledPayment($payments ?? $this->payments->findByOrderId($orderId));

        if ($settled === null || ! ($deliveryChanged ?? DB::table('order_events')->where('order_id', $orderId)->where('type', OrderEventType::DELIVERY_CHANGED->value)->exists())) {
            return null;
        }

        return $this->against($settled, $total);
    }

    /** @param array{kind: string, amount: Money} $balance the sentence, in the current locale or the one given */
    public function sentence(array $balance, ?string $locale = null): string
    {
        $amount = $this->formatter->format($balance['amount']->decimalValue(), $balance['amount']->currency());

        return __('orders.delivery_change.balance.'.$balance['kind'], ['amount' => $amount], $locale);
    }
}
