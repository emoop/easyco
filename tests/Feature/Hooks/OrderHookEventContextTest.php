<?php

namespace Tests\Feature\Hooks;

use App\Hooks\HookEventContext;
use App\Services\MoneyOnlyRefundRequest;
use App\Services\MoneyOnlyRefunder;
use App\Services\OrderStatusChanger;
use App\Services\RefundStatusChanger;
use ArrayObject;
use DateTimeImmutable;
use EasyCo\Extensibility\Hook;
use EasyCo\Order\Enums\OrderStatus;
use EasyCo\Order\Order;
use EasyCo\Payment\Enums\RefundChannel;
use EasyCo\Payment\PaymentRefund;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsRefundableOrders;
use Tests\TestCase;

/**
 * ORD-H1 (courier-integration-design.md §15.13.2 G1, §15.13.7): the six order / refund hooks carry a trailing HookEventContext built from
 * the REAL order_events row the call wrote. One call = one context, handed to every hook of that call. A rolled-back call fires nothing,
 * and a throwing listener leaves the change in place.
 */
class OrderHookEventContextTest extends TestCase
{
    use BuildsRefundableOrders;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsAdministrator();
    }

    private function changer(): OrderStatusChanger
    {
        return app(OrderStatusChanger::class);
    }

    /** @return ArrayObject<int, array{0: string, 1: list<mixed>}> every firing of the named hooks, in order */
    private function capture(string ...$hooks): ArrayObject
    {
        $seen = new ArrayObject();

        foreach ($hooks as $hook) {
            Hook::action($hook, function (mixed ...$args) use ($seen, $hook): void {
                $seen[] = [$hook, $args];
            });
        }

        return $seen;
    }

    /** @return list<array<string, mixed>> */
    private function firings(ArrayObject $seen, string $hook): array
    {
        return array_values(array_map(static fn (array $f): array => $f[1], array_filter($seen->getArrayCopy(), static fn (array $f): bool => $f[0] === $hook)));
    }

    private function lastEvent(string $orderId, string $type): object
    {
        return DB::table('order_events')->where('order_id', $orderId)->where('type', $type)->orderByDesc('id')->firstOrFail();
    }

    /** The context is the one the real row describes. */
    private function assertContextIs(mixed $context, object $row, string $message = ''): void
    {
        $this->assertInstanceOf(HookEventContext::class, $context, $message);
        $this->assertSame('oe:'.$row->id, $context->eventKey, $message);
        $this->assertSame((new DateTimeImmutable((string) $row->occurred_at))->getTimestamp(), $context->occurredAt->getTimestamp(), $message);
        $this->assertSame($row->staff_id === null ? null : (string) $row->staff_id, $context->staffId, $message);
        $this->assertNotNull($context->staffId, 'the administrator who acted is the actor');
        $this->assertSame($row->reason, $context->reason, $message);
    }

    /** @return array{orderId: string, saleLineIds: list<string>, variationIds: list<string>, payment: mixed} */
    private function order(OrderStatus $status = OrderStatus::SHIPPED): array
    {
        return $this->refundableOrder([['quantity' => 4, 'unit' => 1000]], status: $status, shippingMinor: 500);
    }

    private function partialReturn(array $order, string $reason = 'two came back'): void
    {
        $this->changer()->recordReturn($order['orderId'], [['originatingSaleLineId' => $order['saleLineIds'][0], 'quantityReturned' => 2, 'restock' => true]], $this->at(), $reason);
    }

    private function owedRefundOf(array $order): PaymentRefund
    {
        $this->partialReturn($order);

        return $this->refundsOf($order['payment'])[0];
    }

    // ---- order.status_changed ----------------------------------------------------------------------------------------------------------

    public function test_status_changed_fires_once_after_commit_with_the_context_of_its_event_row(): void
    {
        $order = $this->order(OrderStatus::PLACED);
        $seen = $this->capture('order.status_changed');

        $this->changer()->confirm($order['orderId'], $this->at(), 'checked by phone');

        $fired = $this->firings($seen, 'order.status_changed');
        $this->assertCount(1, $fired);
        [$aggregate, $from, $to, $context] = $fired[0];
        $this->assertInstanceOf(Order::class, $aggregate);
        $this->assertSame(OrderStatus::PLACED, $from);
        $this->assertSame(OrderStatus::CONFIRMED, $to);
        $this->assertContextIs($context, $this->lastEvent($order['orderId'], 'status_changed'));
        $this->assertSame('checked by phone', $context->reason);
    }

    // ---- order.returned ------------------------------------------------------------------------------------------------------------------

    public function test_returned_fires_once_for_a_partial_return_with_the_context_of_the_returned_row(): void
    {
        $order = $this->order();
        $seen = $this->capture('order.returned', 'order.status_changed');

        $this->partialReturn($order);

        $fired = $this->firings($seen, 'order.returned');
        $this->assertCount(1, $fired);
        $this->assertSame([], $this->firings($seen, 'order.status_changed'), 'a partial return moves no status');
        [$aggregate, $transaction, $context] = $fired[0];
        $this->assertInstanceOf(Order::class, $aggregate);
        $this->assertNotEmpty($transaction->saleLines(), 'the refund lines the call wrote');
        $this->assertContextIs($context, $this->lastEvent($order['orderId'], 'returned'));
        $this->assertSame('two came back', $context->reason);
    }

    // ---- order.cancelled -----------------------------------------------------------------------------------------------------------------

    public function test_cancelled_fires_once_with_the_reason_and_the_status_rows_context(): void
    {
        $order = $this->order(OrderStatus::CONFIRMED);
        $seen = $this->capture('order.cancelled', 'order.status_changed');

        $this->changer()->cancel($order['orderId'], $this->at(), 'customer changed their mind');

        $fired = $this->firings($seen, 'order.cancelled');
        $this->assertCount(1, $fired);
        [$aggregate, $reason, $context] = $fired[0];
        $this->assertInstanceOf(Order::class, $aggregate);
        $this->assertSame('customer changed their mind', $reason);
        $this->assertContextIs($context, $this->lastEvent($order['orderId'], 'status_changed'));
        $this->assertSame($context->eventKey, $this->firings($seen, 'order.status_changed')[0][3]->eventKey);
    }

    // ---- the refusal: one call, one context -----------------------------------------------------------------------------------------------

    public function test_a_refusal_gives_the_same_event_key_on_status_changed_returned_cancelled_and_the_refund_hook(): void
    {
        $order = $this->order(OrderStatus::SHIPPED);
        $seen = $this->capture('order.status_changed', 'order.returned', 'order.cancelled', 'order.refund_recorded');

        $this->changer()->cancel($order['orderId'], $this->at(), 'refused at delivery');

        $row = $this->lastEvent($order['orderId'], 'status_changed');
        $keys = [];

        foreach (['order.status_changed' => 3, 'order.returned' => 2, 'order.cancelled' => 2, 'order.refund_recorded' => 2] as $hook => $position) {
            $fired = $this->firings($seen, $hook);
            $this->assertCount(1, $fired, $hook);
            $this->assertContextIs($fired[0][$position], $row, $hook);
            $keys[] = $fired[0][$position]->eventKey;
        }

        $this->assertCount(1, array_unique($keys), 'one refusal, one eventKey');
        $this->assertSame(OrderStatus::SHIPPED, $this->firings($seen, 'order.status_changed')[0][1]);
        $this->assertSame(OrderStatus::CANCELLED, $this->firings($seen, 'order.status_changed')[0][2]);
    }

    // ---- order.refund_recorded -------------------------------------------------------------------------------------------------------------

    public function test_refund_recorded_fires_once_for_a_partial_return_with_the_context_of_that_call(): void
    {
        $order = $this->order();
        $seen = $this->capture('order.refund_recorded', 'order.refund_paid_out');

        $this->partialReturn($order);

        $fired = $this->firings($seen, 'order.refund_recorded');
        $this->assertCount(1, $fired);
        $this->assertSame([], $this->firings($seen, 'order.refund_paid_out'), 'an OWED refund is not money returned');
        [$aggregate, $refund, $context] = $fired[0];
        $this->assertInstanceOf(Order::class, $aggregate);
        $this->assertInstanceOf(PaymentRefund::class, $refund);
        $this->assertContextIs($context, $this->lastEvent($order['orderId'], 'returned'));
    }

    public function test_a_money_only_refund_fires_refund_recorded_with_its_own_event_rows_context(): void
    {
        $order = $this->order();
        $seen = $this->capture('order.refund_recorded');

        app(MoneyOnlyRefunder::class)->record($order['orderId'], new MoneyOnlyRefundRequest(
            shipping: $this->eur(300),
            adjustment: $this->eur(0),
            reason: 'goodwill',
            channel: RefundChannel::CASH,
        ), $this->at());

        $fired = $this->firings($seen, 'order.refund_recorded');
        $this->assertCount(1, $fired);
        $this->assertContextIs($fired[0][2], $this->lastEvent($order['orderId'], 'refund_owed'));
        $this->assertSame('goodwill', $fired[0][2]->reason);
    }

    // ---- order.refund_paid_out -------------------------------------------------------------------------------------------------------------

    public function test_refund_paid_out_fires_once_with_the_context_of_its_event_row(): void
    {
        $order = $this->order();
        $refund = $this->owedRefundOf($order);
        $seen = $this->capture('order.refund_paid_out');

        app(RefundStatusChanger::class)->markPaidOut($refund->id(), new DateTimeImmutable('2026-09-27 10:30:00'), null, 'handed over in cash', $this->at());

        $fired = $this->firings($seen, 'order.refund_paid_out');
        $this->assertCount(1, $fired);
        [$aggregate, $paid, $context] = $fired[0];
        $this->assertInstanceOf(Order::class, $aggregate);
        $this->assertSame($refund->id(), $paid->id());
        $this->assertContextIs($context, $this->lastEvent($order['orderId'], 'refund_paid_out'));
        $this->assertSame('handed over in cash', $context->reason);
    }

    // ---- order.refund_cancelled ------------------------------------------------------------------------------------------------------------

    public function test_refund_cancelled_fires_once_with_the_context_of_its_event_row(): void
    {
        $order = $this->order();
        $refund = $this->owedRefundOf($order);
        $seen = $this->capture('order.refund_cancelled');

        app(RefundStatusChanger::class)->cancelOwed($refund->id(), 'the customer keeps the goods', $this->at());

        $fired = $this->firings($seen, 'order.refund_cancelled');
        $this->assertCount(1, $fired);
        [$aggregate, $cancelled, $context] = $fired[0];
        $this->assertInstanceOf(Order::class, $aggregate);
        $this->assertSame($refund->id(), $cancelled->id());
        $this->assertContextIs($context, $this->lastEvent($order['orderId'], 'refund_cancelled'));
        $this->assertSame('the customer keeps the goods', $context->reason);
    }

    // ---- the context itself ------------------------------------------------------------------------------------------------------------------

    public function test_the_context_is_plain_and_serialisable_with_an_id_not_a_name(): void
    {
        $order = $this->order(OrderStatus::PLACED);
        $seen = $this->capture('order.status_changed');
        $this->changer()->confirm($order['orderId'], $this->at(), 'ok');

        $context = $this->firings($seen, 'order.status_changed')[0][3];
        $json = json_decode((string) json_encode($context), true);

        $this->assertSame(['eventKey', 'occurredAt', 'staffId', 'reason'], array_keys($json));
        $this->assertSame($context->eventKey, $json['eventKey']);
        $this->assertSame((string) Auth::guard('staff')->user()->id, $json['staffId']);
        $this->assertStringNotContainsString(Auth::guard('staff')->user()->name, (string) json_encode($context), 'an id, never a name');
    }

    // ---- after commit: a rolled-back call fires nothing --------------------------------------------------------------------------------------

    public function test_a_call_inside_an_outer_transaction_that_rolls_back_fires_nothing(): void
    {
        $order = $this->order(OrderStatus::PLACED);
        $seen = $this->capture('order.status_changed');

        DB::beginTransaction();
        $this->changer()->confirm($order['orderId'], $this->at());
        $this->assertSame([], $this->firings($seen, 'order.status_changed'), 'nothing fires while the outer transaction is open');
        DB::rollBack();

        $this->assertSame([], $this->firings($seen, 'order.status_changed'), 'and nothing fires after the rollback');
        $this->assertSame(0, DB::table('order_events')->where('order_id', $order['orderId'])->where('type', 'status_changed')->count());
    }

    public function test_a_call_inside_an_outer_transaction_that_commits_fires_once_after_the_commit(): void
    {
        $order = $this->order(OrderStatus::PLACED);
        $seen = $this->capture('order.status_changed');

        DB::beginTransaction();
        $this->changer()->confirm($order['orderId'], $this->at());
        $this->assertSame([], $this->firings($seen, 'order.status_changed'));
        DB::commit();

        $this->assertCount(1, $this->firings($seen, 'order.status_changed'));
    }

    // ---- a failing listener changes nothing ---------------------------------------------------------------------------------------------------

    public function test_a_throwing_listener_leaves_the_order_change_in_place(): void
    {
        $order = $this->order(OrderStatus::PLACED);
        Hook::action('order.status_changed', function (): void {
            throw new \RuntimeException('a module failed');
        });
        $seen = $this->capture('order.status_changed');

        $this->changer()->confirm($order['orderId'], $this->at());

        $this->assertSame('confirmed', DB::table('orders')->where('id', $order['orderId'])->value('status'));
        $this->assertSame(1, DB::table('order_events')->where('order_id', $order['orderId'])->where('type', 'status_changed')->count());
        $this->assertCount(1, $this->firings($seen, 'order.status_changed'), 'the next listener still ran');
    }
}
