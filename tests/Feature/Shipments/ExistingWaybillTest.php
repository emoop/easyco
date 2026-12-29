<?php

namespace Tests\Feature\Shipments;

use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Settings\Contracts\SiteSettingsRepository;
use App\Shipments\OrderEditGuard;
use App\Shipments\VoucherMessages;
use App\Services\Exceptions\TrackingRecordRefusedException;
use App\Services\OrderTrackingRecorder;
use App\Filament\Resources\OrderResource;
use Filament\Actions\Testing\TestAction;
use App\Services\OrderStatusChanger;
use DateTimeImmutable;
use EasyCo\Order\Enums\OrderStatus;
use EasyCo\Shipments\Contracts\ShipmentRepository;
use EasyCo\Shipments\CreatedParcel;
use EasyCo\Shipments\Enums\DestinationKind;
use EasyCo\Shipments\Shipment;
use EasyCo\Shipments\ShipmentParcelSpec;
use EasyCo\Shipments\ShipmentSpec;
use EasyCo\Shipping\Carrier\CarrierCapability;
use EasyCo\Shipping\Carrier\CarrierRegistration;
use EasyCo\Shipping\Carrier\CarrierRegistry;
use EasyCo\Shipping\Carrier\ShipmentOutcome;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsRefundableOrders;
use Tests\Concerns\EnablesBoxNow;
use Tests\Feature\Mail\ActsAsMailStaff;
use Tests\TestCase;

/**
 * COUR-4c: `couriers.<code>.waybills` decides only whether a NEW waybill may be created. An existing one is shown, printed, looked up and cancelled whatever the
 * mode, by its courier's gateway (BOX NOW, and Econt as a module would add it). Fake gateways only: no network.
 */
class ExistingWaybillTest extends TestCase
{
    use ActsAsMailStaff;
    use BuildsRefundableOrders;
    use EnablesBoxNow;
    use RefreshDatabase;

    private const NUMBER = '1234567890';

    private FakeVoucherGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gateway = new FakeVoucherGateway;
        $this->actAsPanelAdministrator();
    }

    /** @return array<string, array{0: string}> */
    public static function couriers(): array
    {
        return ['BOX NOW' => ['boxnow'], 'Econt' => ['econt']];
    }

    /** The courier switched on, with a gateway, and the stored mode MANUAL. */
    private function manualCourier(string $code): void
    {
        if ($code === 'boxnow') {
            $this->enableBoxNow();
        } else {
            $this->enableCourier($code);
            $this->app->make(CarrierRegistry::class)->addCapability($code, CarrierCapability::LABEL);
        }

        $this->app->instance(CarrierRegistration::vouchersKey($code), $this->gateway);
        $this->app->instance(CarrierCapability::LABEL->containerKey($code), $this->gateway);
        app(SiteSettingsRepository::class)->set("couriers.{$code}.waybills", 'manual');
    }

    private function order(string $courier): string
    {
        $orderId = $this->refundableOrder([['quantity' => 1, 'unit' => 2550]], status: OrderStatus::CONFIRMED, settle: false)['orderId'];
        DB::table('orders')->where('id', $orderId)->update(['carrier_code' => $courier]);

        return $orderId;
    }

    private function waybill(string $orderId, string $courier, string $state = 'created'): void
    {
        $spec = new ShipmentSpec(
            destinationKind: DestinationKind::LOCKER, currency: 'EUR', parcels: [new ShipmentParcelSpec(1000, 2)], destinationRef: '5365', originRef: '2',
            serviceCode: 'locker', requestSnapshot: ['courier' => $courier, 'order_number_prefix' => '', 'order_number' => $orderId.'-1'],
        );
        $shipment = Shipment::request($orderId, 1, $courier, $spec, 7, new DateTimeImmutable);
        $repo = app(ShipmentRepository::class);
        $repo->save($shipment);
        $now = new DateTimeImmutable;

        $state === 'unknown'
            ? $shipment->markUnknown('unknown_outcome', $now)
            : $shipment->markCreated('REQ-'.$orderId, self::NUMBER, [new CreatedParcel(1, self::NUMBER, self::NUMBER)], $now);

        $repo->save($shipment);

        if ($state === 'created') {
            DB::table('orders')->where('id', $orderId)->update(['tracking_number' => self::NUMBER]);
        }
    }

    private function page(string $orderId): Testable
    {
        return Livewire::test(ViewOrder::class, ['record' => $orderId]);
    }

    private function block(Testable $page): string
    {
        $html = $page->html();
        $at = strpos($html, 'data-voucher-block');

        return $at === false ? '' : substr($html, $at);
    }

    private function labelUrl(string $orderId): string
    {
        return route('filament.admin.orders.voucher-label', ['order' => $orderId]);
    }

    private function stateOf(string $orderId): ?string
    {
        return DB::table('shipments')->where('order_id', $orderId)->value('state');
    }

    #[DataProvider('couriers')]
    public function test_manual_mode_still_shows_prints_and_cancels_a_live_waybill(string $courier): void
    {
        $this->manualCourier($courier);
        $orderId = $this->order($courier);
        $this->waybill($orderId, $courier);

        $page = $this->page($orderId);
        $block = $this->block($page);

        $this->assertStringContainsString('data-voucher-state="created"', $block);
        $this->assertStringContainsString(self::NUMBER, $block);
        $this->assertStringContainsString('data-voucher-label', $block);
        $this->assertStringContainsString('cancelVoucher', $block);
        $this->assertStringNotContainsString('data-voucher-form', $block);
        $this->assertStringNotContainsString('data-voucher-create', $block);

        $this->gateway->answerLabel(FakeVoucherGateway::pdf());
        $this->get($this->labelUrl($orderId))->assertOk();

        $this->gateway->answerCancel(ShipmentOutcome::ok(200));
        $page->callAction('cancelVoucher')->assertNotified(VoucherMessages::text('shipments.notify.cancelled', $courier));

        $this->assertSame('cancelled', $this->stateOf($orderId));

        // cancelled, manual mode: no create form, the number is typed by hand again
        $after = $this->page($orderId);
        $this->assertStringNotContainsString('data-voucher-block', $after->html());
        $after->assertActionVisible(\Filament\Actions\Testing\TestAction::make('record_tracking')->schemaComponent());
    }

    /** COUR-4c.2: the page looks the live waybill up once per request, and again after a write in the same request: never a stale answer. */
    public function test_a_cancel_is_seen_by_the_render_of_the_same_request_with_one_lookup_on_each_side(): void
    {
        $this->manualCourier('boxnow');
        $orderId = $this->order('boxnow');
        $this->waybill($orderId, 'boxnow');
        // shipped: the delivery-change dialog, which asks with a lookup of its own, is not offered, so every lookup counted here is the page's
        DB::table('orders')->where('id', $orderId)->update(['status' => OrderStatus::SHIPPED->value]);

        $lookups = 0;
        DB::listen(function ($query) use (&$lookups): void {
            $lookups += preg_match('/from .shipments. where .order_id. = \? and .state. in/', $query->sql);
        });

        $page = $this->page($orderId);
        $this->assertSame(1, $lookups, 'one render, one lookup');

        $page->mountAction('cancelVoucher');
        $this->gateway->answerCancel(ShipmentOutcome::ok(200));
        $lookups = 0;
        $page->callMountedAction();

        $this->assertSame('cancelled', $this->stateOf($orderId));
        $this->assertArrayHasKey('html', $page->effects);
        $this->assertStringNotContainsString('data-voucher-block', $page->html(), 'the same request already draws the page without the waybill');
        $page->assertActionVisible(TestAction::make('record_tracking')->schemaComponent());
        // one before the write, one after it (ShipmentService reads the shipment by its id, under its own lock)
        $this->assertSame(2, $lookups);
    }

    /**
     * COUR-4c.3: a status change from the order page answers with a redirect to the page itself and draws nothing in its own request (Livewire skips the render),
     * so what staff see next is a new request: it must not show the waybill the refusal has just cancelled.
     */
    #[DataProvider('couriers')]
    public function test_after_refusing_an_order_the_page_shows_nothing_of_the_cancelled_waybill(string $courier): void
    {
        $this->manualCourier($courier);
        $orderId = $this->order($courier);
        $this->waybill($orderId, $courier);
        $this->gateway->answerCancel(ShipmentOutcome::ok(200));

        $page = $this->page($orderId);
        $this->assertStringContainsString('data-voucher-label', $this->block($page));
        $page->callAction('cancel')->assertRedirect(OrderResource::getUrl('view', ['record' => $orderId]));

        $this->assertSame('cancelled', $this->stateOf($orderId));
        $this->assertArrayNotHasKey('html', $page->effects, 'the request that changed the status renders nothing');

        $next = $this->page($orderId)->html();
        $this->assertStringNotContainsString('data-voucher-block', $next);
        $this->assertStringNotContainsString('data-voucher-label', $next);
        $this->assertStringNotContainsString('cancelVoucher', $next);
    }

    /** A status change that does not touch the waybill leaves the block as it was. */
    #[DataProvider('couriers')]
    public function test_after_shipping_an_order_the_block_of_its_waybill_stays(string $courier): void
    {
        $this->manualCourier($courier);
        $orderId = $this->order($courier);
        $this->waybill($orderId, $courier);

        $this->page($orderId)->callAction('ship')->assertRedirect(OrderResource::getUrl('view', ['record' => $orderId]));

        $this->assertSame('shipped', DB::table('orders')->where('id', $orderId)->value('status'));
        $this->assertSame('created', $this->stateOf($orderId));
        $block = $this->block($this->page($orderId));
        $this->assertStringContainsString('data-voucher-state="created"', $block);
        $this->assertStringContainsString('data-voucher-label', $block);
        $this->assertStringContainsString('cancelVoucher', $block);
    }

    /** forgetLiveShipment() is the one place that forgets the lookup AND the block already built from it. */
    public function test_forgetting_the_live_waybill_also_forgets_the_prepared_block(): void
    {
        $this->manualCourier('boxnow');
        $orderId = $this->order('boxnow');
        $this->waybill($orderId, 'boxnow');

        $page = $this->page($orderId)->instance();
        $this->assertTrue($page->voucherBlockData()['applies']);

        DB::table('shipments')->where('order_id', $orderId)->update(['state' => 'cancelled']);
        $page->forgetLiveShipment();

        $this->assertNull($page->liveShipment());
        $this->assertFalse($page->voucherBlockData()['applies']);
    }

    #[DataProvider('couriers')]
    public function test_manual_mode_without_a_waybill_has_no_block_and_creating_is_refused(string $courier): void
    {
        $this->manualCourier($courier);
        $orderId = $this->order($courier);

        $page = $this->page($orderId);
        $this->assertStringNotContainsString('data-voucher-block', $page->html());

        $page->set('voucherSize', '2')->call('createVoucher')->assertNotified(VoucherMessages::text('shipments.reason.courier_not_ready', null));

        $this->assertNull($this->stateOf($orderId));
        $this->assertSame([], $this->gateway->creates);
    }

    #[DataProvider('couriers')]
    public function test_the_courier_of_an_existing_waybill_is_the_shipments_not_the_orders(string $courier): void
    {
        $other = $courier === 'boxnow' ? 'econt' : 'boxnow';
        $this->manualCourier($courier);
        $orderId = $this->order($other);
        $this->waybill($orderId, $courier);

        $block = $this->block($this->page($orderId));
        $this->assertStringContainsString('data-voucher-label', $block);
        $this->assertStringContainsString('cancelVoucher', $block);

        $this->gateway->answerLabel(FakeVoucherGateway::pdf());
        $this->get($this->labelUrl($orderId))->assertOk();
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function unavailable(): array
    {
        $out = [];

        foreach (['boxnow', 'econt'] as $courier) {
            $out["{$courier} switched off"] = [$courier, 'courier_off'];
            $out["{$courier} without a gateway"] = [$courier, 'no_gateway'];
        }

        return $out;
    }

    #[DataProvider('unavailable')]
    public function test_without_the_courier_the_number_and_state_stay_and_a_sentence_says_why(string $courier, string $why): void
    {
        $this->manualCourier($courier);
        $orderId = $this->order($courier);
        $this->waybill($orderId, $courier);

        $why === 'courier_off'
            ? app(SiteSettingsRepository::class)->set("couriers.{$courier}.enabled", '0')
            : $this->app->offsetUnset(CarrierRegistration::vouchersKey($courier));

        foreach (['bg', 'en'] as $locale) {
            app()->setLocale($locale);
            $block = $this->block($this->page($orderId));

            $this->assertStringContainsString('data-voucher-state="created"', $block);
            $this->assertStringContainsString(self::NUMBER, $block);
            $this->assertStringContainsString('data-voucher-unavailable="'.$why.'"', $block);
            $this->assertStringContainsString(e(VoucherMessages::text('shipments.block.unavailable.'.$why, $courier)), $block);
            $this->assertStringNotContainsString('data-voucher-label', $block);
            $this->assertStringNotContainsString('cancelVoucher', $block);
        }

        $this->get($this->labelUrl($orderId))->assertStatus(409);
        $this->assertSame([], $this->gateway->labels);
    }

    #[DataProvider('couriers')]
    public function test_an_unclear_waybill_can_still_be_looked_up_in_manual_mode(string $courier): void
    {
        $this->manualCourier($courier);
        $orderId = $this->order($courier);
        $this->waybill($orderId, $courier, 'unknown');

        $page = $this->page($orderId);
        $this->assertStringContainsString('resolveVoucher', $this->block($page));

        $this->gateway->answerFind(ShipmentOutcome::ok(200, null, [self::NUMBER]));
        $page->callAction('resolveVoucher')->assertNotified(VoucherMessages::text('shipments.notify.created', $courier));
    }

    #[DataProvider('couriers')]
    public function test_manual_mode_keeps_the_edit_lock_and_the_cancel_on_a_refused_order(string $courier): void
    {
        $this->manualCourier($courier);
        $orderId = $this->order($courier);
        $this->waybill($orderId, $courier);

        $this->assertTrue(app(OrderEditGuard::class)->blocks($orderId, OrderStatus::CONFIRMED));

        $this->gateway->answerCancel(ShipmentOutcome::ok(200));
        app(OrderStatusChanger::class)->cancel($orderId, new DateTimeImmutable);

        $this->assertSame([self::NUMBER], $this->gateway->cancels);
        $this->assertSame('cancelled', $this->stateOf($orderId));
    }

    private function makeUnavailable(string $courier, string $why): void
    {
        $why === 'courier_off'
            ? app(SiteSettingsRepository::class)->set("couriers.{$courier}.enabled", '0')
            : $this->app->offsetUnset(CarrierRegistration::vouchersKey($courier));
    }

    /** @return array<string, mixed> the shipment row and its history, to see that nothing moved */
    private function stored(string $orderId): array
    {
        $row = (array) DB::table('shipments')->where('order_id', $orderId)->first();

        return $row + ['events' => DB::table('shipment_events')->where('shipment_id', $row['id'])->count()];
    }

    /** A stale tab: the buttons are not drawn, the actions are still called. */
    #[DataProvider('unavailable')]
    public function test_a_stale_tab_is_refused_on_the_server_with_the_reason(string $courier, string $why): void
    {
        foreach (['cancelVoucher' => 'created', 'resolveVoucher' => 'unknown'] as $action => $state) {
            $this->manualCourier($courier);
            $orderId = $this->order($courier);
            $this->waybill($orderId, $courier, $state);
            $page = $this->page($orderId);
            $this->makeUnavailable($courier, $why);
            $before = $this->stored($orderId);

            $page->callAction($action)->assertNotified(VoucherMessages::text('shipments.block.unavailable.'.$why, $courier));

            $this->assertSame($before, $this->stored($orderId), $action);
            $this->assertSame([], $this->gateway->cancels, $action);
            $this->assertSame([], $this->gateway->finds, $action);
        }
    }

    #[DataProvider('unavailable')]
    public function test_refusing_an_order_still_changes_the_status_and_says_the_waybill_was_not_cancelled(string $courier, string $why): void
    {
        $this->manualCourier($courier);
        $orderId = $this->order($courier);
        $this->waybill($orderId, $courier);
        $this->makeUnavailable($courier, $why);
        $before = $this->stored($orderId);

        $this->page($orderId)->callAction('cancel', data: ['reason' => 'changed mind'])
            ->assertNotified(VoucherMessages::text('shipments.auto_cancel.not_done', $courier, ['reason' => VoucherMessages::reason('courier_not_ready', $courier)]));

        $this->assertSame('cancelled', DB::table('orders')->where('id', $orderId)->value('status'));
        $this->assertSame($before, $this->stored($orderId));
        $this->assertSame([], $this->gateway->cancels);
    }

    private function manualAction(): TestAction
    {
        return TestAction::make('record_tracking')->schemaComponent(true, 'infolist');
    }

    private function numberOf(string $orderId): ?string
    {
        return DB::table('orders')->where('id', $orderId)->value('tracking_number');
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function modes(): array
    {
        return ['BOX NOW manual' => ['boxnow', 'manual'], 'BOX NOW one-click' => ['boxnow', 'one_click'], 'Econt manual' => ['econt', 'manual'], 'Econt one-click' => ['econt', 'one_click']];
    }

    #[DataProvider('modes')]
    public function test_a_live_waybills_number_cannot_be_replaced_by_hand(string $courier, string $mode): void
    {
        $this->manualCourier($courier);
        app(SiteSettingsRepository::class)->set("couriers.{$courier}.waybills", $mode);
        $orderId = $this->order($courier);
        $this->waybill($orderId, $courier);

        foreach (['bg', 'en'] as $locale) {
            app()->setLocale($locale);
            $page = $this->page($orderId);
            $page->assertActionDoesNotExist($this->manualAction());
            $this->assertStringContainsString(e(__('shipments.block.manual_locked')), $this->block($page));
        }

        try {
            OrderResource::recordManualNumber($orderId, 'HAND-1');
            $this->fail('the server took a number typed over a live waybill');
        } catch (TrackingRecordRefusedException $e) {
            $this->assertSame(__('shipments.block.manual_locked'), $e->getMessage());
        }

        $this->assertSame(self::NUMBER, $this->numberOf($orderId));

        // a module (and the service) still write through the recorder
        $this->assertTrue(app(OrderTrackingRecorder::class)->record($orderId, 'MODULE-1', OrderTrackingRecorder::SOURCE_MANUAL, new DateTimeImmutable));
    }

    /** @return array<string, array{0: string, 1: ?string}> */
    public static function typingStaysPossible(): array
    {
        $out = [];

        foreach (['boxnow', 'econt'] as $courier) {
            $out["{$courier} no number yet"] = [$courier, null];
            $out["{$courier} switched off"] = [$courier, 'courier_off'];
            $out["{$courier} without a gateway"] = [$courier, 'no_gateway'];
        }

        return $out;
    }

    #[DataProvider('typingStaysPossible')]
    public function test_a_number_can_still_be_typed_so_the_order_is_never_stuck(string $courier, ?string $why): void
    {
        $this->manualCourier($courier);
        $orderId = $this->order($courier);
        $this->waybill($orderId, $courier, $why === null ? 'unknown' : 'created');

        if ($why !== null) {
            $this->makeUnavailable($courier, $why);
        }

        $page = $this->page($orderId);
        $this->assertStringNotContainsString('data-voucher-manual-locked', $page->html());
        $page->callAction($this->manualAction(), data: ['number' => 'HAND-1'])->assertHasNoActionErrors();

        $this->assertSame('HAND-1', $this->numberOf($orderId));
    }
}
