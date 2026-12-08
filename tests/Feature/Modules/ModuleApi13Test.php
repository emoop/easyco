<?php

namespace Tests\Feature\Modules;

use App\Couriers\CourierDirectory;
use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Modules\ModuleAccess;
use App\Settings\Contracts\SiteSettingsRepository;
use App\Shipments\ShipmentResult;
use App\Shipments\VoucherBlock;
use App\Shipments\VoucherMessages;
use DateTimeImmutable;
use EasyCo\Order\Enums\OrderStatus;
use EasyCo\Payment\Contracts\PaymentRepository;
use EasyCo\Payment\Enums\PaymentStatus;
use EasyCo\Payment\Payment;
use EasyCo\Pricing\Money;
use EasyCo\Shipping\Carrier\CarrierCapability;
use EasyCo\Shipping\Carrier\CarrierRegistration;
use EasyCo\Shipping\Carrier\CarrierRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\BuildsRefundableOrders;
use Tests\Concerns\EnablesBoxNow;
use Tests\Concerns\MakesPickupPointOrders;
use Tests\Feature\Mail\ActsAsMailStaff;
use Tests\Feature\Shipments\FakeVoucherGateway;
use Tests\TestCase;

/** MOD-7a (module_api 1.3): the permission helper, `bad_input`, the courier-named texts, what a panel gets, the COD helper. The label link has its own test. */
class ModuleApi13Test extends TestCase
{
    use ActsAsMailStaff;
    use BuildsRefundableOrders;
    use EnablesBoxNow;
    use MakesPickupPointOrders;
    use RefreshDatabase;

    public function test_the_permission_helper_follows_the_modules_page_permission(): void
    {
        $this->assertFalse(ModuleAccess::canManage(), 'nobody is signed in');

        $this->actAsPanelAdministrator();

        $this->assertTrue(ModuleAccess::canManage());
    }

    public function test_bad_input_has_a_neutral_text_in_both_languages(): void
    {
        $this->assertSame('bad_input', ShipmentResult::REFUSAL_BAD_INPUT);

        foreach (['bg' => 'Невалидна стойност във формата за товарителница.', 'en' => 'A value in the waybill form is not valid.'] as $locale => $text) {
            app()->setLocale($locale);

            $this->assertSame($text, VoucherMessages::reason('bad_input'));
            $this->assertSame($text, VoucherMessages::reason('bad_input', 'econt'));
            $this->assertStringNotContainsString('BOX NOW', VoucherMessages::forResult(ShipmentResult::refused(ShipmentResult::REFUSAL_BAD_INPUT)));
        }
    }

    public function test_a_refusal_text_names_the_courier_of_the_order(): void
    {
        foreach (['bg', 'en'] as $locale) {
            app()->setLocale($locale);

            foreach (['auth_failed', 'rejected', 'courier_unavailable', 'unknown_outcome', 'cannot_cancel', 'sender_missing'] as $code) {
                $econt = VoucherMessages::reason($code, 'econt');
                $box = VoucherMessages::reason($code, 'boxnow');

                $this->assertStringNotContainsString('BOX NOW', $econt, $locale.' '.$code);
                $this->assertStringContainsString(CourierDirectory::label('econt'), $econt, $locale.' '.$code);
                $this->assertStringContainsString('BOX NOW', $box, $locale.' '.$code);
            }

            $this->assertStringNotContainsString('BOX NOW', VoucherMessages::forResult(ShipmentResult::labelUnavailable('rejected'), 'speedy'));
            $this->assertStringNotContainsString('BOX NOW', VoucherMessages::reason('rejected'), 'no courier: the neutral word, never BOX NOW');
        }
    }

    public function test_the_locker_order_refusal_stays_boxnow_only_text(): void
    {
        app()->setLocale('en');

        $this->assertStringContainsString('BOX NOW', VoucherMessages::reason('not_a_locker_order', 'boxnow'));
    }

    private function order(string $courier, string $kind): string
    {
        $orderId = $this->refundableOrder([['quantity' => 1, 'unit' => 2550]], status: OrderStatus::CONFIRMED, settle: false)['orderId'];
        $this->deliverToPickupPoint($orderId);
        DB::table('orders')->where('id', $orderId)->update(['carrier_code' => $courier, 'pickup_point_reference' => '5365', 'pickup_point_name' => 'Test Point 1', 'pickup_point_address' => 'Test street 1']);
        DB::table('order_pickup_points')->insert([
            'order_id' => $orderId, 'point_id' => null, 'carrier_code' => $courier, 'external_ref' => '5365', 'kind' => $kind,
            'name' => 'Test Point 1', 'address_line' => 'Test street 1', 'settlement_name' => 'Sofia', 'postcode' => '1000', 'created_at' => now(),
        ]);

        $payment = Payment::create($orderId, 'cash_on_delivery', Money::fromMinorUnits(2550, 'EUR'), PaymentStatus::PENDING);
        $payment->recordAttemptResult(PaymentStatus::PENDING, null, null, new DateTimeImmutable('2026-09-28 09:00:00'));
        app(PaymentRepository::class)->save($payment);

        return $orderId;
    }

    private function oneClick(string $code): void
    {
        $this->app->instance(CarrierRegistration::vouchersKey($code), new FakeVoucherGateway);
        $this->app->instance(CarrierCapability::LABEL->containerKey($code), new FakeVoucherGateway);
        app(SiteSettingsRepository::class)->set("couriers.{$code}.waybills", 'one_click');
    }

    public function test_the_block_hands_a_panel_the_order_id_and_a_read_only_destination_and_no_contact_data(): void
    {
        $this->enableBoxNow();
        $this->oneClick('boxnow');
        $settings = app(SiteSettingsRepository::class);
        $settings->set('couriers.boxnow.test.origin_id', '2');
        $settings->set('couriers.boxnow.sender_name', 'Shop Test Ltd');
        $settings->set('couriers.boxnow.sender_phone', '+35921234567');
        $settings->set('couriers.boxnow.sender_email', 'shop@example.test');
        $orderId = $this->order('boxnow', 'locker');

        $block = app(VoucherBlock::class)->forOrder($orderId, 'boxnow', 'confirmed');

        $this->assertTrue($block['showForm']);
        $this->assertSame($orderId, $block['orderId']);
        $this->assertSame(['kind', 'name', 'code', 'address'], array_keys($block['destination']));
        $this->assertSame('pickup_point', $block['destination']['kind']);
        $this->assertSame('5365', $block['destination']['code']);
        $this->assertSame('Test Point 1', $block['destination']['name']);

        $json = (string) json_encode($block['destination']);
        $order = app(\EasyCo\Order\Contracts\OrderRepository::class)->findById($orderId);
        $this->assertStringNotContainsString($order->phone(), $json);
        $this->assertStringNotContainsString($order->email(), $json);
    }

    public function test_an_address_order_has_an_address_destination_and_no_destination_while_there_is_no_form(): void
    {
        $this->enableBoxNow();
        $this->oneClick('boxnow');
        $orderId = $this->order('boxnow', 'locker');
        DB::table('orders')->where('id', $orderId)->update(['delivery_type' => 'street_address', 'pickup_point_reference' => null, 'pickup_point_name' => null,
            'pickup_point_address' => null, 'pickup_point_kind' => null, 'settlement' => null, 'city' => 'Sofia', 'postal_code' => '1000', 'address_line_1' => 'ul. Test 5']);
        DB::table('order_pickup_points')->where('order_id', $orderId)->delete();

        $block = app(VoucherBlock::class)->forOrder($orderId, 'boxnow', 'placed');

        $this->assertSame($orderId, $block['orderId']);
        $this->assertNull($block['destination'], 'no create form: no destination');
    }

    public function test_the_sms_line_is_shown_for_boxnow_only(): void
    {
        $this->actAsPanelAdministrator();
        $this->enableBoxNow();
        $this->oneClick('boxnow');
        $settings = app(SiteSettingsRepository::class);
        $settings->set('couriers.boxnow.test.origin_id', '2');
        $settings->set('couriers.boxnow.sender_name', 'Shop Test Ltd');
        $settings->set('couriers.boxnow.sender_phone', '+35921234567');
        $settings->set('couriers.boxnow.sender_email', 'shop@example.test');
        app()->setLocale('en');
        $boxnow = $this->order('boxnow', 'locker');

        $this->assertStringContainsString('BOX NOW sends its messages', Livewire::test(ViewOrder::class, ['record' => $boxnow])->html());

        // another courier with a one-click gateway: the same block, without BOX NOW's own sentence
        $this->enableCourier('econt');
        $this->app->make(CarrierRegistry::class)->addCapability('econt', CarrierCapability::LABEL);
        $this->oneClick('econt');
        $econt = $this->order('econt', 'office');
        $html = Livewire::test(ViewOrder::class, ['record' => $econt])->html();

        $this->assertStringContainsString('data-voucher-form', $html, 'the block of the other courier is drawn');
        $this->assertStringNotContainsString('BOX NOW', $html);
    }

    public function test_the_cod_helper_is_the_rule_of_the_core(): void
    {
        $cod = $this->order('boxnow', 'locker');
        $prepaid = $this->refundableOrder([['quantity' => 1, 'unit' => 2550]], status: OrderStatus::CONFIRMED, settle: false)['orderId'];

        $helper = app(\App\Shipments\CollectOnDelivery::class);

        $this->assertSame(2550, $helper->minor($cod));
        $this->assertSame(app(\App\Shipments\ShipmentRequestAssembler::class)->codMinor($cod), $helper->minor($cod));
        $this->assertNull($helper->minor($prepaid));
    }
}
