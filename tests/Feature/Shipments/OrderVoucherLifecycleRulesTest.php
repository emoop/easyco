<?php

namespace Tests\Feature\Shipments;

use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Services\Exceptions\OrderEditBlockedByVoucherException;
use App\Services\OrderEditor;
use App\Services\OrderPromotionCodeChange;
use App\Services\OrderStatusChanger;
use App\Settings\Contracts\SiteSettingsRepository;
use App\Shipments\OrderEditGuard;
use App\Shipments\ShipmentService;
use ArrayObject;
use DateTimeImmutable;
use EasyCo\Extensibility\Hook;
use EasyCo\Order\Enums\OrderStatus;
use EasyCo\Order\Exceptions\OrderNotEditableException;
use EasyCo\Order\Persistence\Eloquent\OrderModel;
use EasyCo\Payment\Contracts\PaymentRepository;
use EasyCo\Payment\Enums\PaymentStatus;
use EasyCo\Payment\Payment;
use EasyCo\Pricing\Money;
use EasyCo\Shipments\Contracts\ShipmentRepository;
use EasyCo\Shipments\CreatedParcel;
use EasyCo\Shipments\Enums\DestinationKind;
use EasyCo\Shipments\Shipment;
use EasyCo\Shipments\ShipmentParcelSpec;
use EasyCo\Shipments\ShipmentSpec;
use EasyCo\Shipping\Carrier\CarrierRegistration;
use EasyCo\Shipping\Carrier\ShipmentError;
use EasyCo\Shipping\Carrier\ShipmentOutcome;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsRefundableOrders;
use Tests\Concerns\EnablesBoxNow;
use Tests\Concerns\MakesPickupPointOrders;
use Tests\Feature\Mail\ActsAsMailStaff;
use Tests\TestCase;
use Tests\Support\ReadsSentNotifications;

/**
 * COUR-3a.6, parts C, D and E (courier-integration-design.md §15.16): the tracking number leaves the order when its voucher is cancelled, an order edit is
 * refused while a voucher is live, and refusing a confirmed order cancels its live voucher after the commit. FakeVoucherGateway, no network.
 */
class OrderVoucherLifecycleRulesTest extends TestCase
{
    use ReadsSentNotifications;
    use ActsAsMailStaff;
    use BuildsRefundableOrders;
    use EnablesBoxNow;
    use MakesPickupPointOrders;
    use RefreshDatabase;

    private FakeVoucherGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();

        $this->enableBoxNow();
        $this->gateway = new FakeVoucherGateway;
        $this->app->instance(CarrierRegistration::vouchersKey('boxnow'), $this->gateway);
        app(SiteSettingsRepository::class)->set('couriers.boxnow.waybills', 'one_click');
        $this->actorId = (int) $this->actAsPanelAdministrator()->getKey();
    }

    private int $actorId;

    private function order(OrderStatus $status = OrderStatus::CONFIRMED): string
    {
        $orderId = $this->refundableOrder([['quantity' => 1, 'unit' => 2550]], status: $status, settle: false)['orderId'];
        $this->deliverToPickupPoint($orderId);
        DB::table('order_pickup_points')->insert([
            'order_id' => $orderId, 'point_id' => null, 'carrier_code' => 'boxnow', 'external_ref' => '5365', 'kind' => 'locker',
            'name' => 'Test Locker 1', 'address_line' => 'Test street 1', 'settlement_name' => 'Sofia', 'postcode' => '1000', 'created_at' => now(),
        ]);
        DB::table('orders')->where('id', $orderId)->update(['carrier_code' => 'boxnow']);
        $payment = Payment::create($orderId, 'cash_on_delivery', Money::fromMinorUnits(2550, 'EUR'), PaymentStatus::PENDING);
        $payment->recordAttemptResult(PaymentStatus::PENDING, null, null, new DateTimeImmutable('2026-09-28 09:00:00'));
        app(PaymentRepository::class)->save($payment);

        return $orderId;
    }

    /** A shipment of the given state, stored through the repository. @return string the shipment id */
    private function shipment(string $orderId, string $state, int $attempt = 1, string $number = '1234567890'): string
    {
        $spec = new ShipmentSpec(
            destinationKind: DestinationKind::LOCKER, currency: 'EUR', parcels: [new ShipmentParcelSpec(1000, 2)], destinationRef: '5365', originRef: '2',
            serviceCode: 'locker', requestSnapshot: ['courier' => 'boxnow', 'order_number_prefix' => '', 'order_number' => $orderId.'-'.$attempt],
        );
        $shipment = Shipment::request($orderId, $attempt, 'boxnow', $spec, 7, new DateTimeImmutable);
        $repo = app(ShipmentRepository::class);
        $repo->save($shipment);
        $now = new DateTimeImmutable;

        match ($state) {
            'created', 'cancel_requested', 'cancelled' => $shipment->markCreated('REQ-'.$orderId.$attempt, $number, [new CreatedParcel(1, $number, $number)], $now),
            'failed' => $shipment->markFailed('phone_invalid', $now),
            'unknown' => $shipment->markUnknown('unknown_outcome', $now),
            default => null,
        };

        if ($state === 'cancel_requested' || $state === 'cancelled') {
            $shipment->requestCancel($now, 7);
        }

        if ($state === 'cancelled') {
            $shipment->markCancelled($now, 7);
        }

        $repo->save($shipment);

        return (string) $shipment->id();
    }

    private function trackingOf(string $orderId): ?string
    {
        $v = DB::table('orders')->where('id', $orderId)->value('tracking_number');

        return $v === null ? null : (string) $v;
    }

    private function statusOf(string $orderId): string
    {
        return (string) DB::table('orders')->where('id', $orderId)->value('status');
    }

    private function capture(string $hook): ArrayObject
    {
        $seen = new ArrayObject;
        Hook::action($hook, function (mixed ...$args) use ($seen): void {
            $seen[] = $args;
        });

        return $seen;
    }

    // ---- C: cancel clears the number ----------------------------------------------------------------------------------------------------------

    public function test_a_cancelled_voucher_clears_the_orders_number_writes_the_history_row_and_fires_the_hook_once(): void
    {
        $orderId = $this->order();
        $this->shipment($orderId, 'created');
        DB::table('orders')->where('id', $orderId)->update(['tracking_number' => '1234567890']);
        $seen = $this->capture('order.tracking_recorded');
        $shipmentId = (string) DB::table('shipments')->where('order_id', $orderId)->value('id');
        $this->gateway->answerCancel(ShipmentOutcome::ok(200));

        $result = app(ShipmentService::class)->cancel($shipmentId, $this->actorId);

        $this->assertSame('cancelled', $result->kind);
        $this->assertNull($this->trackingOf($orderId));
        $event = DB::table('order_events')->where('order_id', $orderId)->where('type', 'tracking_recorded')->first();
        $this->assertSame('Ваучерът е анулиран, номерът е премахнат (беше 1234567890)', $event->reason);
        $this->assertCount(1, $seen);
        $this->assertSame('shipment_cancelled', $seen[0][4]);
        $this->assertNull($seen[0][2], 'the new number is null');
        $this->assertSame('confirmed', $this->statusOf($orderId), 'the status is never touched by the voucher');
    }

    public function test_a_number_typed_by_hand_is_never_wiped_by_a_cancel(): void
    {
        $orderId = $this->order();
        $shipmentId = $this->shipment($orderId, 'created');
        DB::table('orders')->where('id', $orderId)->update(['tracking_number' => 'HAND-9999']);
        $seen = $this->capture('order.tracking_recorded');
        $this->gateway->answerCancel(ShipmentOutcome::ok(200));

        $this->assertSame('cancelled', app(ShipmentService::class)->cancel($shipmentId, $this->actorId)->kind);

        $this->assertSame('HAND-9999', $this->trackingOf($orderId));
        $this->assertCount(0, $seen);
        $this->assertSame(0, DB::table('order_events')->where('order_id', $orderId)->where('type', 'tracking_recorded')->count());
    }

    public function test_an_unconfirmed_cancel_keeps_the_number(): void
    {
        $orderId = $this->order();
        $shipmentId = $this->shipment($orderId, 'created');
        DB::table('orders')->where('id', $orderId)->update(['tracking_number' => '1234567890']);
        $this->gateway->answerCancel(ShipmentOutcome::unknown('timeout'));

        $this->assertSame('cancel_pending', app(ShipmentService::class)->cancel($shipmentId, $this->actorId)->kind);

        $this->assertSame('1234567890', $this->trackingOf($orderId));
    }

    public function test_a_voucher_cancelled_after_its_order_was_cancelled_still_clears_the_number(): void
    {
        $orderId = $this->order(OrderStatus::CANCELLED);
        $shipmentId = $this->shipment($orderId, 'created');
        DB::table('orders')->where('id', $orderId)->update(['tracking_number' => '1234567890']);
        $this->gateway->answerCancel(ShipmentOutcome::ok(200));

        $this->assertSame('cancelled', app(ShipmentService::class)->cancel($shipmentId, $this->actorId)->kind);

        $this->assertNull($this->trackingOf($orderId));
    }

    public function test_the_timeline_row_of_each_source_is_in_plain_words(): void
    {
        $orderId = $this->order();
        $recorder = app(\App\Services\OrderTrackingRecorder::class);
        $recorder->record($orderId, 'ABC-1234', 'manual', new DateTimeImmutable);
        $recorder->record($orderId, '7777777777', 'shipment_created', new DateTimeImmutable);
        $recorder->record($orderId, null, 'shipment_cancelled', new DateTimeImmutable);

        $reasons = DB::table('order_events')->where('order_id', $orderId)->where('type', 'tracking_recorded')->orderBy('id')->pluck('reason')->all();

        $this->assertSame(['Номерът за проследяване е записан: ABC-1234', 'Ваучерът е създаден, номер 7777777777', 'Ваучерът е анулиран, номерът е премахнат (беше 7777777777)'], $reasons);
    }

    // ---- D: the edit guard ------------------------------------------------------------------------------------------------------------------

    /** @return array<string, array{0: string, 1: ?string, 2: bool}> status, shipment state (null = none), blocked */
    public static function guardMatrix(): array
    {
        $rows = [];

        foreach (['confirmed', 'shipped', 'delivered'] as $status) {
            foreach ([null, 'requesting', 'created', 'unknown', 'cancel_requested', 'failed', 'cancelled'] as $state) {
                $live = in_array($state, ['requesting', 'created', 'unknown', 'cancel_requested'], true);
                $rows[$status.' / '.($state ?? 'no shipment')] = [$status, $state, $live && in_array($status, ['confirmed', 'shipped'], true)];
            }
        }

        return $rows;
    }

    #[DataProvider('guardMatrix')]
    public function test_the_guard_matrix(string $status, ?string $state, bool $blocked): void
    {
        $orderId = $this->order(OrderStatus::from($status));

        if ($state !== null) {
            $this->shipment($orderId, $state);
        }

        $guard = app(OrderEditGuard::class);
        $this->assertSame($blocked, $guard->blocks($orderId, OrderStatus::from($status)));

        if ($blocked) {
            $this->expectException(OrderEditBlockedByVoucherException::class);
        }

        $guard->assertAllowed($orderId, OrderStatus::from($status));
        $this->addToAssertionCount(1);
    }

    /** @return array<string, array{0: string, 1: bool}> */
    public static function confirmedStates(): array
    {
        return [
            'requesting' => ['requesting', true], 'created' => ['created', true], 'unknown' => ['unknown', true], 'cancel_requested' => ['cancel_requested', true],
            'failed' => ['failed', false], 'cancelled' => ['cancelled', false],
        ];
    }

    #[DataProvider('confirmedStates')]
    public function test_the_order_editor_refuses_a_confirmed_order_with_a_live_voucher_and_changes_nothing(string $state, bool $refused): void
    {
        $orderId = $this->order();
        $this->shipment($orderId, $state);
        $before = DB::table('orders')->where('id', $orderId)->first();
        $events = DB::table('order_events')->where('order_id', $orderId)->count();

        try {
            app(OrderEditor::class)->apply($orderId, (int) $before->edit_revision, [], OrderPromotionCodeChange::unchanged(), null, null, null, new DateTimeImmutable);
            $this->assertFalse($refused, 'the edit was expected to be refused');
        } catch (OrderEditBlockedByVoucherException) {
            $this->assertTrue($refused);
            $after = DB::table('orders')->where('id', $orderId)->first();
            $this->assertSame((int) $before->edit_revision, (int) $after->edit_revision, 'a refused edit changes nothing');
            $this->assertSame($events, DB::table('order_events')->where('order_id', $orderId)->count());
        }
    }

    public function test_a_shipped_or_delivered_order_is_still_refused_by_the_existing_status_gate_whatever_the_voucher_says(): void
    {
        foreach ([OrderStatus::SHIPPED, OrderStatus::DELIVERED] as $status) {
            $orderId = $this->order($status);
            $this->shipment($orderId, 'created');
            $revision = (int) DB::table('orders')->where('id', $orderId)->value('edit_revision');

            try {
                app(OrderEditor::class)->apply($orderId, $revision, [], OrderPromotionCodeChange::unchanged(), null, null, null, new DateTimeImmutable);
                $this->fail('a '.$status->value.' order must not be editable');
            } catch (OrderNotEditableException $e) {
                $this->assertSame($status, $e->status(), 'refused by the status gate (the voucher guard never refuses a delivered order)');
            }
        }
    }

    public function test_the_edit_button_is_disabled_with_the_message_while_a_voucher_is_live_and_enabled_after_the_cancel(): void
    {
        $orderId = $this->order();
        $shipmentId = $this->shipment($orderId, 'created');

        $html = Livewire::test(ViewOrder::class, ['record' => $orderId])->html();
        $at = strpos($html, "mountAction('edit_order'");
        $button = substr($html, (int) strrpos(substr($html, 0, (int) $at), '<button'), 700);
        $this->assertStringContainsString('aria-disabled="true"', $button, 'the edit button is greyed');
        $this->assertStringContainsString(explode('«', __('shipments.edit_blocked'))[0], $button, 'and says why');

        $this->gateway->answerCancel(ShipmentOutcome::ok(200));
        app(ShipmentService::class)->cancel($shipmentId, $this->actorId);

        $this->assertStringNotContainsString(explode('«', __('shipments.edit_blocked'))[0], Livewire::test(ViewOrder::class, ['record' => $orderId])->html());
    }

    public function test_the_edit_actions_own_runner_turns_the_voucher_refusal_into_the_notification(): void
    {
        // The edit action is greyed while a voucher is live, so a refusal reaches the runner only from a stale page: the runner is called directly.
        $orderId = $this->order();
        $this->shipment($orderId, 'created');
        $record = OrderModel::findOrFail($orderId);
        $method = new \ReflectionMethod(\App\Filament\Resources\OrderResource::class, 'runOrderAction');

        $method->invoke(null, $record, null, function () use ($orderId): void {
            app(OrderEditor::class)->apply($orderId, (int) DB::table('orders')->where('id', $orderId)->value('edit_revision'), [], OrderPromotionCodeChange::unchanged(), null, null, null, new DateTimeImmutable);
        }, 'done');

        $sent = json_encode($this->pulledNotifications()->values()->map->toArray()->all(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString(explode('«', __('shipments.edit_blocked'))[0], (string) $sent);
        $this->assertStringNotContainsString('"done"', (string) $sent, 'no success notification');
    }

    // ---- E: refusing a confirmed order cancels its live voucher --------------------------------------------------------------------------------

    private function refuse(string $orderId): void
    {
        Livewire::test(ViewOrder::class, ['record' => $orderId])->callAction('cancel', data: ['reason' => 'changed mind']);
    }

    public function test_refusing_a_confirmed_order_cancels_its_voucher_and_says_so(): void
    {
        $orderId = $this->order();
        $this->shipment($orderId, 'created');
        DB::table('orders')->where('id', $orderId)->update(['tracking_number' => '1234567890']);
        $this->gateway->answerCancel(ShipmentOutcome::ok(200));

        Livewire::test(ViewOrder::class, ['record' => $orderId])
            ->callAction('cancel', data: ['reason' => 'changed mind'])
            ->assertNotified(\App\Shipments\VoucherMessages::text('shipments.notify.cancelled', 'boxnow'));

        $this->assertSame('cancelled', $this->statusOf($orderId));
        $this->assertSame('cancelled', DB::table('shipments')->where('order_id', $orderId)->value('state'));
        $this->assertCount(1, $this->gateway->cancels);
        $this->assertNull($this->trackingOf($orderId));
    }

    public function test_a_courier_that_refuses_the_cancel_never_undoes_the_refusal_of_the_order(): void
    {
        $orderId = $this->order();
        $this->shipment($orderId, 'created');
        $this->gateway->answerCancel(ShipmentOutcome::failed(ShipmentError::CANNOT_CANCEL));

        Livewire::test(ViewOrder::class, ['record' => $orderId])
            ->callAction('cancel', data: ['reason' => 'changed mind'])
            ->assertNotified(\App\Shipments\VoucherMessages::text('shipments.auto_cancel.refused', 'boxnow', ['reason' => \App\Shipments\VoucherMessages::text('shipments.reason.cannot_cancel', 'boxnow')]));

        $this->assertSame('cancelled', $this->statusOf($orderId));
        $this->assertSame('created', DB::table('shipments')->where('order_id', $orderId)->value('state'));
    }

    public function test_an_unanswered_cancel_leaves_cancel_requested_and_the_order_refused(): void
    {
        $orderId = $this->order();
        $this->shipment($orderId, 'created');
        $this->gateway->answerCancel(ShipmentOutcome::unknown('timeout'));

        Livewire::test(ViewOrder::class, ['record' => $orderId])
            ->callAction('cancel', data: ['reason' => 'x'])
            ->assertNotified(\App\Shipments\VoucherMessages::text('shipments.auto_cancel.pending', 'boxnow'));

        $this->assertSame('cancelled', $this->statusOf($orderId));
        $this->assertSame('cancel_requested', DB::table('shipments')->where('order_id', $orderId)->value('state'));
    }

    public function test_an_unclear_voucher_is_not_touched_at_the_courier_and_the_message_says_to_check(): void
    {
        foreach (['unknown', 'requesting'] as $state) {
            $orderId = $this->order();
            $this->shipment($orderId, $state);

            Livewire::test(ViewOrder::class, ['record' => $orderId])
                ->callAction('cancel', data: ['reason' => 'x'])
                ->assertNotified(\App\Shipments\VoucherMessages::text('shipments.auto_cancel.unclear', 'boxnow'));

            $this->assertSame('cancelled', $this->statusOf($orderId));
        }

        $this->assertSame([], $this->gateway->cancels, 'no cancel call for an unclear voucher');
    }

    public function test_a_shipped_order_refused_touches_nothing_at_the_courier_and_says_nothing_about_vouchers(): void
    {
        $orderId = $this->order(OrderStatus::SHIPPED);
        $this->shipment($orderId, 'created');

        $page = Livewire::test(ViewOrder::class, ['record' => $orderId])->callAction('cancel', data: ['reason' => 'x']);

        $this->assertSame('cancelled', $this->statusOf($orderId));
        $this->assertSame([], $this->gateway->cancels);
        $this->assertSame('created', DB::table('shipments')->where('order_id', $orderId)->value('state'));
        $page->assertNotNotified(\App\Shipments\VoucherMessages::text('shipments.notify.cancelled', 'boxnow'));
    }

    public function test_a_delivered_order_cannot_be_refused_by_the_changer_today_and_nothing_is_called(): void
    {
        $orderId = $this->order(OrderStatus::DELIVERED);
        $this->shipment($orderId, 'created');

        try {
            app(OrderStatusChanger::class)->cancel($orderId, new DateTimeImmutable);
            $this->fail('delivered -> cancelled is not a legal move today');
        } catch (\App\Services\Exceptions\OrderTransitionRefusedException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame([], $this->gateway->cancels);
        $this->assertSame('delivered', $this->statusOf($orderId));
    }

    public function test_an_order_with_no_voucher_is_refused_with_no_courier_call(): void
    {
        $orderId = $this->order();

        $this->refuse($orderId);

        $this->assertSame('cancelled', $this->statusOf($orderId));
        $this->assertSame([], $this->gateway->cancels);
    }

    public function test_a_change_made_by_the_system_cancels_the_voucher_with_no_notification(): void
    {
        $orderId = $this->order();
        $this->shipment($orderId, 'created');
        $this->gateway->answerCancel(ShipmentOutcome::ok(200));
        auth('staff')->logout();

        app(OrderStatusChanger::class)->cancel($orderId, new DateTimeImmutable, 'system');

        $this->assertSame('cancelled', $this->statusOf($orderId));
        $this->assertSame('cancelled', DB::table('shipments')->where('order_id', $orderId)->value('state'));
        $this->assertCount(1, $this->gateway->cancels);
    }

    public function test_an_exception_in_the_voucher_cancel_never_undoes_the_status_change(): void
    {
        $orderId = $this->order();
        $this->shipment($orderId, 'created');
        $this->app->instance(ShipmentRepository::class, new class implements ShipmentRepository
        {
            public function save(Shipment $shipment): void {}

            public function findById(string $id): ?Shipment
            {
                return null;
            }

            public function findLiveByOrderId(string $orderId): ?Shipment
            {
                throw new \RuntimeException('boom');
            }

            public function findByOrderId(string $orderId): array
            {
                return [];
            }

            public function nextAttemptFor(string $orderId): int
            {
                return 1;
            }
        });

        app(OrderStatusChanger::class)->cancel($orderId, new DateTimeImmutable, 'x');

        $this->assertSame('cancelled', $this->statusOf($orderId));
    }
}
