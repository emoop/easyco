<?php

namespace Tests\Feature\Modules;

use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Settings\Contracts\SiteSettingsRepository;
use EasyCo\Order\Enums\OrderStatus;
use EasyCo\Shipping\Carrier\CarrierRegistration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\BuildsRefundableOrders;
use Tests\Concerns\EnablesBoxNow;
use Tests\Concerns\MakesPickupPointOrders;
use Tests\Feature\Mail\ActsAsMailStaff;
use Tests\Feature\Shipments\FakeVoucherGateway;
use Tests\TestCase;

/**
 * MOD-5.1: the order page builds the voucher block's data (and a module panel) in ViewOrder::render(). It must not cost a single query on an order for which
 * the block is not shown (measured against origin/main: the same query counts on all four kinds of order; see the MOD-5.1 report).
 */
class OrderPageQueryCountTest extends TestCase
{
    use ActsAsMailStaff;
    use BuildsRefundableOrders;
    use EnablesBoxNow;
    use MakesPickupPointOrders;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enableBoxNow();
        $this->app->instance(CarrierRegistration::vouchersKey('boxnow'), new FakeVoucherGateway);
        $settings = app(SiteSettingsRepository::class);
        $settings->set('couriers.boxnow.waybills', 'one_click');
        $settings->set('couriers.boxnow.test.origin_id', '2');
        $settings->set('couriers.boxnow.sender_name', 'Shop Test Ltd');
        $settings->set('couriers.boxnow.sender_phone', '+35921234567');
        $settings->set('couriers.boxnow.sender_email', 'shop@example.test');
        $this->actAsPanelAdministrator();
    }

    private function order(?string $carrier): string
    {
        $orderId = $this->refundableOrder([['quantity' => 1, 'unit' => 2550]], status: OrderStatus::CONFIRMED, settle: false)['orderId'];
        DB::table('orders')->where('id', $orderId)->update(['carrier_code' => $carrier]);

        return $orderId;
    }

    /** A BOX NOW order delivered to a locker: the voucher block is shown for it. */
    private function pickupOrder(): string
    {
        $orderId = $this->order('boxnow');
        $this->deliverToPickupPoint($orderId);
        DB::table('order_pickup_points')->insert([
            'order_id' => $orderId, 'point_id' => null, 'carrier_code' => 'boxnow', 'external_ref' => '5365', 'kind' => 'locker',
            'name' => 'Test Locker 1', 'address_line' => 'Test street 1', 'settlement_name' => 'Sofia', 'postcode' => '1000', 'created_at' => now(),
        ]);

        return $orderId;
    }

    /** @return array{load: int, roundTrip: int, html: string} */
    private function measure(string $orderId): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $page = Livewire::test(ViewOrder::class, ['record' => $orderId]);
        $load = count(DB::getQueryLog());

        DB::flushQueryLog();
        $page->call('$refresh');
        $round = count(DB::getQueryLog());
        DB::disableQueryLog();

        return ['load' => $load, 'roundTrip' => $round, 'html' => $page->html()];
    }

    public function test_an_order_without_a_one_click_courier_is_not_asked_for_a_block(): void
    {
        foreach ([null, 'econt', 'boxnow'] as $carrier) {
            $data = Livewire::test(ViewOrder::class, ['record' => $this->order($carrier)])->call('$refresh')->instance()->voucherBlockData();

            $this->assertSame(['applies' => false, 'block' => [], 'panelHtml' => null, 'defaults' => []], $data, (string) $carrier.': no block data is built (boxnow here is a street-address order)');
        }

        $shown = Livewire::test(ViewOrder::class, ['record' => $this->pickupOrder()])->instance()->voucherBlockData();
        $this->assertTrue($shown['applies']);
        $this->assertSame('boxnow', $shown['block']['courier']);
    }

    public function test_the_block_is_still_shown_for_the_box_now_order(): void
    {
        $m = $this->measure($this->pickupOrder());

        $this->assertStringContainsString('data-voucher-block', $m['html']);
        $this->assertStringNotContainsString('data-voucher-block', $this->measure($this->order('boxnow'))['html'], 'a street-address order has no block');
    }
}
