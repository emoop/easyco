<?php

namespace Tests\Feature;

use App\Hooks\HookEventContext;
use App\Services\Exceptions\TrackingRecordRefusedException;
use App\Services\OrderTrackingRecorder;
use ArrayObject;
use DateTimeImmutable;
use EasyCo\Extensibility\Hook;
use EasyCo\Order\Enums\OrderStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsRefundableOrders;
use Tests\TestCase;

/**
 * COUR-3a.1 (courier-integration-design.md §15.7, §15.13.4): OrderTrackingRecorder, the only writer of orders.tracking_number, and its hook
 * `order.tracking_recorded`. Statuses: a set / manual edit in placed, confirmed, shipped; refused in delivered, cancelled, refunded; a CLEAR with the source
 * `shipment_cancelled` accepted in every status; the same value again is no change (no event, no hook).
 */
class OrderTrackingRecorderTest extends TestCase
{
    use BuildsRefundableOrders;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsAdministrator();
    }

    private function recorder(): OrderTrackingRecorder
    {
        return app(OrderTrackingRecorder::class);
    }

    private function orderIn(OrderStatus $status): string
    {
        return $this->refundableOrder([['quantity' => 1, 'unit' => 1000]], status: $status)['orderId'];
    }

    private function numberOf(string $orderId): ?string
    {
        $value = DB::table('orders')->where('id', $orderId)->value('tracking_number');

        return $value === null ? null : (string) $value;
    }

    private function events(string $orderId): array
    {
        return DB::table('order_events')->where('order_id', $orderId)->where('type', 'tracking_recorded')->orderBy('id')->get()->all();
    }

    /** @return ArrayObject<int, list<mixed>> */
    private function captureTracking(): ArrayObject
    {
        $seen = new ArrayObject();
        Hook::action('order.tracking_recorded', function (mixed ...$args) use ($seen): void {
            $seen[] = $args;
        });

        return $seen;
    }

    /** @return array<string, array{string, bool}> */
    public static function statuses(): array
    {
        return [
            'placed' => ['placed', true],
            'confirmed' => ['confirmed', true],
            'shipped' => ['shipped', true],
            'delivered' => ['delivered', false],
            'cancelled' => ['cancelled', false],
            'refunded' => ['refunded', false],
        ];
    }

    // ---- the status matrix ---------------------------------------------------------------------------------------------------------------

    #[DataProvider('statuses')]
    public function test_a_set_is_allowed_in_placed_confirmed_and_shipped_and_refused_in_the_closed_statuses(string $status, bool $allowed): void
    {
        $orderId = $this->orderIn(OrderStatus::from($status));

        if (! $allowed) {
            try {
                $this->recorder()->record($orderId, 'ABC-1234', OrderTrackingRecorder::SOURCE_MANUAL, new DateTimeImmutable);
                $this->fail('a set in '.$status.' must be refused');
            } catch (TrackingRecordRefusedException $e) {
                $this->assertSame(TrackingRecordRefusedException::STATUS_NOT_ALLOWED, $e->reason);
            }

            $this->assertNull($this->numberOf($orderId));
            $this->assertSame([], $this->events($orderId));

            return;
        }

        $this->assertTrue($this->recorder()->record($orderId, 'ABC-1234', OrderTrackingRecorder::SOURCE_MANUAL, new DateTimeImmutable));
        $this->assertSame('ABC-1234', $this->numberOf($orderId));
        $this->assertCount(1, $this->events($orderId));
    }

    #[DataProvider('statuses')]
    public function test_a_manual_edit_follows_the_same_rule_as_a_set(string $status, bool $allowed): void
    {
        $orderId = $this->orderIn(OrderStatus::from($status));
        DB::table('orders')->where('id', $orderId)->update(['tracking_number' => 'OLD-1234']);

        if (! $allowed) {
            $this->expectException(TrackingRecordRefusedException::class);
        }

        $this->recorder()->record($orderId, 'NEW-5678', OrderTrackingRecorder::SOURCE_MANUAL, new DateTimeImmutable);

        $this->assertSame('NEW-5678', $this->numberOf($orderId));
    }

    #[DataProvider('everyStatus')]
    public function test_a_clear_by_a_cancelled_voucher_is_accepted_in_every_status(string $status): void
    {
        $orderId = $this->orderIn(OrderStatus::from($status));
        DB::table('orders')->where('id', $orderId)->update(['tracking_number' => 'VCH-0001']);

        $this->assertTrue($this->recorder()->record($orderId, null, OrderTrackingRecorder::SOURCE_SHIPMENT_CANCELLED, new DateTimeImmutable, '77'));

        $this->assertNull($this->numberOf($orderId));
        $this->assertCount(1, $this->events($orderId));
    }

    /** @return array<string, array{string}> */
    public static function everyStatus(): array
    {
        return ['placed' => ['placed'], 'confirmed' => ['confirmed'], 'shipped' => ['shipped'], 'delivered' => ['delivered'], 'cancelled' => ['cancelled'], 'refunded' => ['refunded']];
    }

    /** @return array<string, array{string}> */
    public static function closedStatuses(): array
    {
        return ['delivered' => ['delivered'], 'cancelled' => ['cancelled'], 'refunded' => ['refunded']];
    }

    #[DataProvider('closedStatuses')]
    public function test_a_clear_by_hand_is_refused_where_a_set_is_refused(string $status): void
    {
        $orderId = $this->orderIn(OrderStatus::from($status));
        DB::table('orders')->where('id', $orderId)->update(['tracking_number' => 'VCH-0001']);

        try {
            $this->recorder()->record($orderId, null, OrderTrackingRecorder::SOURCE_MANUAL, new DateTimeImmutable);
            $this->fail('a manual clear in '.$status.' must be refused');
        } catch (TrackingRecordRefusedException $e) {
            $this->assertSame(TrackingRecordRefusedException::STATUS_NOT_ALLOWED, $e->reason);
        }

        $this->assertSame('VCH-0001', $this->numberOf($orderId), 'the number is untouched');
    }

    #[DataProvider('closedStatuses')]
    public function test_a_set_with_a_shipment_source_is_refused_in_the_closed_statuses_too(string $status): void
    {
        $orderId = $this->orderIn(OrderStatus::from($status));

        $this->expectException(TrackingRecordRefusedException::class);

        $this->recorder()->record($orderId, 'VCH-0002', OrderTrackingRecorder::SOURCE_SHIPMENT_CREATED, new DateTimeImmutable, '78');
    }

    // ---- the number ----------------------------------------------------------------------------------------------------------------------------

    /** @return array<string, array{string}> */
    public static function badNumbers(): array
    {
        return ['too short' => ['abc'], 'too long' => [str_repeat('A', 41)], 'a space' => ['AB 1234'], 'cyrillic' => ['АБВГ1234'], 'an underscore' => ['AB_1234'], 'a slash' => ['AB/1234']];
    }

    #[DataProvider('badNumbers')]
    public function test_a_typed_number_must_match_letters_digits_and_hyphens_4_to_40(string $number): void
    {
        $orderId = $this->orderIn(OrderStatus::CONFIRMED);

        try {
            $this->recorder()->record($orderId, $number, OrderTrackingRecorder::SOURCE_MANUAL, new DateTimeImmutable);
            $this->fail('the number must be refused');
        } catch (TrackingRecordRefusedException $e) {
            $this->assertSame(TrackingRecordRefusedException::NUMBER_INVALID, $e->reason);
        }

        $this->assertNull($this->numberOf($orderId));
        $this->assertSame([], $this->events($orderId));
    }

    public function test_the_limits_of_the_pattern_are_accepted(): void
    {
        $orderId = $this->orderIn(OrderStatus::CONFIRMED);

        $this->recorder()->record($orderId, 'a1-b', OrderTrackingRecorder::SOURCE_MANUAL, new DateTimeImmutable);
        $this->assertSame('a1-b', $this->numberOf($orderId));

        $this->recorder()->record($orderId, str_repeat('Z', 40), OrderTrackingRecorder::SOURCE_MANUAL, new DateTimeImmutable);
        $this->assertSame(str_repeat('Z', 40), $this->numberOf($orderId));
    }

    public function test_an_unknown_order_and_an_unknown_source_are_refused(): void
    {
        try {
            $this->recorder()->record('999999', 'ABC-1234', OrderTrackingRecorder::SOURCE_MANUAL, new DateTimeImmutable);
            $this->fail('no such order');
        } catch (TrackingRecordRefusedException $e) {
            $this->assertSame(TrackingRecordRefusedException::ORDER_NOT_FOUND, $e->reason);
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->recorder()->record($this->orderIn(OrderStatus::CONFIRMED), 'ABC-1234', 'made_up', new DateTimeImmutable);
    }

    // ---- the event and "same value again" ------------------------------------------------------------------------------------------------------

    public function test_one_event_is_written_per_change_and_none_for_the_same_value(): void
    {
        $orderId = $this->orderIn(OrderStatus::CONFIRMED);

        $this->assertTrue($this->recorder()->record($orderId, 'ABC-1234', OrderTrackingRecorder::SOURCE_MANUAL, new DateTimeImmutable));
        $this->assertFalse($this->recorder()->record($orderId, 'ABC-1234', OrderTrackingRecorder::SOURCE_MANUAL, new DateTimeImmutable), 'the same value again');
        $this->assertFalse($this->recorder()->record($orderId, '  ABC-1234  ', OrderTrackingRecorder::SOURCE_MANUAL, new DateTimeImmutable), 'the same value, trimmed');

        $events = $this->events($orderId);
        $this->assertCount(1, $events);
        $this->assertNull($events[0]->from_status);
        $this->assertNull($events[0]->to_status);
        $this->assertSame('Номерът за проследяване е записан: ABC-1234', $events[0]->reason);
    }

    public function test_a_correction_is_a_second_event_and_the_column_holds_the_current_number(): void
    {
        $orderId = $this->orderIn(OrderStatus::SHIPPED);

        $this->recorder()->record($orderId, 'ABC-1234', OrderTrackingRecorder::SOURCE_MANUAL, new DateTimeImmutable);
        $this->recorder()->record($orderId, 'XYZ-9999', OrderTrackingRecorder::SOURCE_MANUAL, new DateTimeImmutable);

        $this->assertSame('XYZ-9999', $this->numberOf($orderId));
        $events = $this->events($orderId);
        $this->assertCount(2, $events);
        $this->assertSame('Номерът за проследяване е поправен: XYZ-9999 (беше ABC-1234)', $events[1]->reason);
    }

    public function test_the_history_line_of_a_cancelled_voucher_names_the_number_that_left(): void
    {
        $orderId = $this->orderIn(OrderStatus::CANCELLED);
        DB::table('orders')->where('id', $orderId)->update(['tracking_number' => 'VCH-0001']);

        $this->recorder()->record($orderId, null, OrderTrackingRecorder::SOURCE_SHIPMENT_CANCELLED, new DateTimeImmutable);

        $this->assertSame('Ваучерът е анулиран, номерът е премахнат (беше VCH-0001)', $this->events($orderId)[0]->reason);
    }

    // ---- the hook ---------------------------------------------------------------------------------------------------------------------------------

    public function test_the_hook_fires_once_after_commit_for_a_manual_entry_with_the_context_of_its_row(): void
    {
        $orderId = $this->orderIn(OrderStatus::CONFIRMED);
        $seen = $this->captureTracking();

        $this->recorder()->record($orderId, 'ABC-1234', OrderTrackingRecorder::SOURCE_MANUAL, new DateTimeImmutable);

        $this->assertCount(1, $seen);
        [$id, $carrier, $number, $previous, $source, $shipmentId, $context] = $seen[0];
        $this->assertSame($orderId, $id);
        $this->assertNull($carrier, 'the order has no integrated courier');
        $this->assertSame('ABC-1234', $number);
        $this->assertNull($previous);
        $this->assertSame('manual', $source);
        $this->assertNull($shipmentId, 'manual mode has no shipment');
        $this->assertInstanceOf(HookEventContext::class, $context);

        $row = $this->events($orderId)[0];
        $this->assertSame('oe:'.$row->id, $context->eventKey);
        $this->assertSame((new DateTimeImmutable((string) $row->occurred_at))->getTimestamp(), $context->occurredAt->getTimestamp());
        $this->assertSame((string) $row->staff_id, $context->staffId);
        $this->assertSame($row->reason, $context->reason);
    }

    public function test_the_hook_carries_the_previous_number_for_a_correction_and_the_courier_of_the_order(): void
    {
        $orderId = $this->orderIn(OrderStatus::CONFIRMED);
        DB::table('orders')->where('id', $orderId)->update(['carrier_code' => 'boxnow']);
        $this->recorder()->record($orderId, 'ABC-1234', OrderTrackingRecorder::SOURCE_MANUAL, new DateTimeImmutable);
        $seen = $this->captureTracking();

        $this->recorder()->record($orderId, 'XYZ-9999', OrderTrackingRecorder::SOURCE_MANUAL, new DateTimeImmutable);

        $this->assertCount(1, $seen);
        $this->assertSame('boxnow', $seen[0][1]);
        $this->assertSame('XYZ-9999', $seen[0][2]);
        $this->assertSame('ABC-1234', $seen[0][3]);
    }

    public function test_the_hook_does_not_fire_for_the_same_number_or_a_refused_write(): void
    {
        $orderId = $this->orderIn(OrderStatus::CONFIRMED);
        $this->recorder()->record($orderId, 'ABC-1234', OrderTrackingRecorder::SOURCE_MANUAL, new DateTimeImmutable);
        $closed = $this->orderIn(OrderStatus::DELIVERED);
        $seen = $this->captureTracking();

        $this->recorder()->record($orderId, 'ABC-1234', OrderTrackingRecorder::SOURCE_MANUAL, new DateTimeImmutable);

        try {
            $this->recorder()->record($closed, 'ABC-1234', OrderTrackingRecorder::SOURCE_MANUAL, new DateTimeImmutable);
        } catch (TrackingRecordRefusedException) {
            // refused
        }

        $this->assertCount(0, $seen);
    }

    public function test_a_clear_by_a_cancelled_voucher_fires_once_in_a_cancelled_order_with_the_shipment_id(): void
    {
        $orderId = $this->orderIn(OrderStatus::CANCELLED);
        DB::table('orders')->where('id', $orderId)->update(['tracking_number' => 'VCH-0001']);
        $seen = $this->captureTracking();

        $this->recorder()->record($orderId, null, OrderTrackingRecorder::SOURCE_SHIPMENT_CANCELLED, new DateTimeImmutable, '77');

        $this->assertCount(1, $seen);
        [, , $number, $previous, $source, $shipmentId] = $seen[0];
        $this->assertNull($number);
        $this->assertSame('VCH-0001', $previous);
        $this->assertSame('shipment_cancelled', $source);
        $this->assertSame('77', $shipmentId);
    }

    public function test_a_rolled_back_outer_transaction_fires_nothing_and_a_committed_one_fires_once(): void
    {
        $first = $this->orderIn(OrderStatus::CONFIRMED);
        $second = $this->orderIn(OrderStatus::CONFIRMED);
        $seen = $this->captureTracking();

        DB::beginTransaction();
        $this->recorder()->record($first, 'ABC-1234', OrderTrackingRecorder::SOURCE_MANUAL, new DateTimeImmutable);
        $this->assertCount(0, $seen, 'nothing while the outer transaction is open');
        DB::rollBack();

        $this->assertCount(0, $seen);
        $this->assertNull($this->numberOf($first), 'the write was rolled back');

        DB::beginTransaction();
        $this->recorder()->record($second, 'ABC-5678', OrderTrackingRecorder::SOURCE_MANUAL, new DateTimeImmutable);
        DB::commit();

        $this->assertCount(1, $seen);
    }

    public function test_the_payload_holds_no_personal_data(): void
    {
        $orderId = $this->orderIn(OrderStatus::CONFIRMED);
        $order = DB::table('orders')->where('id', $orderId)->first(['email', 'phone', 'recipient_first_name', 'recipient_last_name']);
        $seen = $this->captureTracking();

        $this->recorder()->record($orderId, 'ABC-1234', OrderTrackingRecorder::SOURCE_MANUAL, new DateTimeImmutable);

        $payload = (string) json_encode($seen[0]);

        foreach ([$order->email, $order->phone, $order->recipient_first_name, $order->recipient_last_name] as $personal) {
            if ($personal !== null && $personal !== '') {
                $this->assertStringNotContainsString((string) $personal, $payload);
            }
        }

        $this->assertCount(7, $seen[0], 'orderId, carrier, number, previous, source, shipmentId, context');
    }

    public function test_a_throwing_listener_leaves_the_write_in_place(): void
    {
        $orderId = $this->orderIn(OrderStatus::CONFIRMED);
        Hook::action('order.tracking_recorded', function (): void {
            throw new \RuntimeException('a module failed');
        });

        $this->recorder()->record($orderId, 'ABC-1234', OrderTrackingRecorder::SOURCE_MANUAL, new DateTimeImmutable);

        $this->assertSame('ABC-1234', $this->numberOf($orderId));
        $this->assertCount(1, $this->events($orderId));
    }
}
