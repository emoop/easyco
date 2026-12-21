<?php

namespace Tests\Feature;

use App\Services\GuestOrderAttacher;
use App\Services\OrderTrackingRecorder;
use DateTimeImmutable;
use EasyCo\Account\Persistence\Eloquent\AccountModel;
use EasyCo\Order\Contracts\OrderRepository;
use EasyCo\Order\Enums\OrderStatus;
use EasyCo\Order\Exceptions\OrderNotEditableException;
use EasyCo\Order\IdentityKeys;
use EasyCo\Order\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\Concerns\BuildsRefundableOrders;
use Tests\Concerns\InsertsCustomerOrders;
use Tests\TestCase;

/**
 * VAL-4d: the order writes that used to go around the aggregate (the tracking number, the owner of a guest order, the «manual shipping price» mark) go through `Order` and the OrderRepository.
 * What each one does to the row (nothing but its own column and updated_at), what it adds on purpose (an event, or no revision bump), and the aggregate's own rules.
 */
class OrderWritesThroughAggregateTest extends TestCase
{
    use BuildsRefundableOrders;
    use InsertsCustomerOrders;
    use RefreshDatabase;

    private const ADDRESS = ['country' => 'BG', 'city' => 'Sofia', 'address_line_1' => 'ul. Vitosha 1'];

    /** @return array<string, mixed> */
    private function row(int|string $orderId): array
    {
        return (array) DB::table('orders')->where('id', $orderId)->first();
    }

    /** @param array<string, mixed> $before @param array<string, mixed> $after @return list<string> the columns that differ */
    private function changed(array $before, array $after): array
    {
        return array_keys(array_filter($after, static fn (mixed $value, string $column): bool => $before[$column] !== $value, ARRAY_FILTER_USE_BOTH));
    }

    private function load(int|string $orderId): Order
    {
        return app(OrderRepository::class)->findById((string) $orderId) ?? $this->fail('no such order');
    }

    private function account(string $email): AccountModel
    {
        $id = DB::table('accounts')->insertGetId(['email' => $email, 'password' => 'x', 'email_verified_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        return AccountModel::query()->findOrFail($id);
    }

    // ---- the tracking number -------------------------------------------------------------------------------------------------------

    public function test_recording_a_tracking_number_writes_only_the_number_and_one_event_and_no_revision_bump(): void
    {
        $this->actingAsAdministrator();
        $orderId = $this->refundableOrder([['quantity' => 1, 'unit' => 1000]], status: OrderStatus::CONFIRMED)['orderId'];
        $before = $this->row($orderId);

        $this->assertTrue(app(OrderTrackingRecorder::class)->record($orderId, '1234567890', OrderTrackingRecorder::SOURCE_MANUAL, new DateTimeImmutable));

        $after = $this->row($orderId);
        $this->assertEqualsCanonicalizing(['tracking_number'], array_diff($this->changed($before, $after), ['updated_at']), 'nothing but the number moved');
        $this->assertSame('1234567890', $after['tracking_number']);
        $this->assertSame($before['edit_revision'], $after['edit_revision'], 'a tracking number is not an edit: a stale admin dialog is NOT refused by it');
        $this->assertSame(1, DB::table('order_events')->where('order_id', $orderId)->where('type', 'tracking_recorded')->count());
        $this->assertSame('1234567890', $this->load($orderId)->trackingNumber());
    }

    public function test_a_status_that_does_not_allow_a_set_still_refuses_and_the_clear_of_a_cancelled_voucher_still_works_in_any_status(): void
    {
        $this->actingAsAdministrator();
        $orderId = $this->refundableOrder([['quantity' => 1, 'unit' => 1000]], status: OrderStatus::CONFIRMED)['orderId'];
        app(OrderTrackingRecorder::class)->record($orderId, '1234567890', OrderTrackingRecorder::SOURCE_MANUAL, new DateTimeImmutable);
        DB::table('orders')->where('id', $orderId)->update(['status' => 'cancelled']);

        try {
            app(OrderTrackingRecorder::class)->record($orderId, '9999999999', OrderTrackingRecorder::SOURCE_MANUAL, new DateTimeImmutable);
            $this->fail('a set in a cancelled order must be refused');
        } catch (\App\Services\Exceptions\TrackingRecordRefusedException) {
            // refused, as before
        }

        $this->assertTrue(app(OrderTrackingRecorder::class)->record($orderId, null, OrderTrackingRecorder::SOURCE_SHIPMENT_CANCELLED, new DateTimeImmutable));
        $this->assertNull($this->row($orderId)['tracking_number']);
    }

    public function test_the_statuses_of_the_service_and_of_the_aggregate_are_one_list(): void
    {
        $this->assertSame(
            OrderTrackingRecorder::WRITABLE_STATUSES,
            array_map(static fn (OrderStatus $status): string => $status->value, Order::TRACKING_WRITABLE_STATUSES),
        );
    }

    public function test_the_aggregate_refuses_a_tracking_number_outside_its_statuses(): void
    {
        $this->actingAsAdministrator();
        $orderId = $this->refundableOrder([['quantity' => 1, 'unit' => 1000]], status: OrderStatus::DELIVERED)['orderId'];
        $order = $this->load($orderId);

        $this->assertFalse($order->recordTracking(null), 'the same value again is no change, in any status');
        $this->expectException(LogicException::class);
        $order->recordTracking('1234567890');
    }

    // ---- the owner of a guest order -----------------------------------------------------------------------------------------------

    public function test_attaching_a_guest_order_writes_only_the_owner_and_one_event_and_no_revision_bump(): void
    {
        $account = $this->account('buyer@example.com');
        $mine = $this->insertOrder(['email' => 'Buyer@Example.com'] + self::ADDRESS);
        $theirs = $this->insertOrder(['email' => 'buyer@example.com', 'account_id' => $this->account('other@example.com')->getKey()] + self::ADDRESS);
        $elsewhere = $this->insertOrder(['email' => 'someone@example.com'] + self::ADDRESS);
        // a real order has its place key from checkout (every repository save recomputes the four identity keys); the synthetic row gets the same one
        DB::table('orders')->where('id', $mine)->update(['place_key' => IdentityKeys::place(false, 'BG', 'Sofia', 'ul. Vitosha 1', null, null)]);
        $before = [$this->row($mine), $this->row($theirs), $this->row($elsewhere)];

        $this->assertSame(1, app(GuestOrderAttacher::class)->attach($account));

        $this->assertSame(['account_id'], array_diff($this->changed($before[0], $this->row($mine)), ['updated_at']));
        $this->assertSame((string) $account->getKey(), (string) $this->row($mine)['account_id']);
        $this->assertSame($before[0]['edit_revision'], $this->row($mine)['edit_revision'], 'an owner is not an edit: a staff member\'s open dialog is NOT refused by it');
        $this->assertSame($before[1], $this->row($theirs), 'another account\'s order is never moved');
        $this->assertSame($before[2], $this->row($elsewhere));

        $events = DB::table('order_events')->where('type', 'account_attached')->get();
        $this->assertCount(1, $events);
        $this->assertSame((string) $mine, (string) $events[0]->order_id);
        $this->assertNull($events[0]->from_status);
        $this->assertNull($events[0]->reason);

        $this->assertSame(0, app(GuestOrderAttacher::class)->attach($account), 'a second run finds nothing');
        $this->assertSame(1, DB::table('order_events')->where('type', 'account_attached')->count());
    }

    public function test_an_order_the_aggregate_cannot_read_is_skipped_and_the_others_still_attach(): void
    {
        $account = $this->account('buyer@example.com');
        $broken = $this->insertOrder(['email' => 'buyer@example.com']);                 // a street order with no country: not an order the aggregate accepts
        $good = $this->insertOrder(['email' => 'buyer@example.com'] + self::ADDRESS);

        $this->assertSame(1, app(GuestOrderAttacher::class)->attach($account));
        $this->assertNull($this->row($broken)['account_id']);
        $this->assertSame((string) $account->getKey(), (string) $this->row($good)['account_id']);
    }

    public function test_the_aggregate_attaches_once_and_never_moves_an_owned_or_anonymised_order(): void
    {
        $order = $this->load($this->insertOrder(['email' => 'buyer@example.com'] + self::ADDRESS));

        $order->attachToAccount('7');
        $this->assertSame('7', $order->accountId());

        $this->expectException(LogicException::class);
        $order->attachToAccount('8');
    }

    // ---- the manual shipping price mark -----------------------------------------------------------------------------------------

    public function test_the_manual_price_mark_round_trips_through_the_repository_and_is_part_of_an_edit(): void
    {
        $this->actingAsAdministrator();
        $orderId = $this->refundableOrder([['quantity' => 1, 'unit' => 1000]], status: OrderStatus::CONFIRMED)['orderId'];

        $order = $this->load($orderId);
        $this->assertFalse($order->shippingPriceIsManual());
        $order->markShippingPriceManual(true);
        app(OrderRepository::class)->save($order);

        $this->assertTrue((bool) $this->row($orderId)['shipping_price_is_manual']);
        $this->assertTrue($this->load($orderId)->shippingPriceIsManual());

        $shipped = $this->refundableOrder([['quantity' => 1, 'unit' => 1000]], status: OrderStatus::SHIPPED)['orderId'];
        $this->expectException(OrderNotEditableException::class);
        $this->load($shipped)->markShippingPriceManual(true);
    }

    /**
     * VAL-4d.1: OrderDeliveryChanger now writes the mark through markShippingPriceManual(), which asserts editable. A delivery change must therefore be
     * allowed in exactly the statuses assertEditable() accepts, or the mark would refuse a change the changer allows. The changer's own gate
     * (lockReason) and the aggregate's are compared for EVERY status.
     */
    public function test_a_delivery_change_is_allowed_in_exactly_the_statuses_where_the_mark_is_editable(): void
    {
        $this->actingAsAdministrator();
        $changer = app(\App\Services\DeliveryChange\OrderDeliveryChanger::class);
        $allowed = [];

        foreach (OrderStatus::cases() as $status) {
            $orderId = $this->refundableOrder([['quantity' => 1, 'unit' => 1000]], status: $status, settle: false)['orderId'];
            $changerAllows = $changer->lockReason($orderId, $status, false) === null;

            try {
                $this->load($orderId)->markShippingPriceManual(true);
                $aggregateAllows = true;
            } catch (OrderNotEditableException) {
                $aggregateAllows = false;
            }

            $this->assertSame($changerAllows, $aggregateAllows, "status {$status->value}: the delivery change and the aggregate disagree about whether the order is editable");

            if ($changerAllows) {
                $allowed[] = $status;
            }
        }

        $this->assertSame([OrderStatus::PLACED, OrderStatus::CONFIRMED], $allowed);
    }

    public function test_a_save_keeps_the_tracking_number_and_the_mark_the_aggregate_loaded(): void
    {
        $this->actingAsAdministrator();
        $orderId = $this->refundableOrder([['quantity' => 1, 'unit' => 1000]], status: OrderStatus::CONFIRMED)['orderId'];
        DB::table('orders')->where('id', $orderId)->update(['tracking_number' => 'ABCD1234', 'shipping_price_is_manual' => true]);

        $order = $this->load($orderId);
        $order->ship();
        app(OrderRepository::class)->save($order);

        $row = $this->row($orderId);
        $this->assertSame('ABCD1234', $row['tracking_number']);
        $this->assertTrue((bool) $row['shipping_price_is_manual']);
        $this->assertSame('shipped', $row['status']);
    }
}
