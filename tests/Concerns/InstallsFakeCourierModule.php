<?php

namespace Tests\Concerns;

use App\Settings\Contracts\SiteSettingsRepository;
use DateTimeImmutable;
use EasyCo\Modules\ComposerModuleSource;
use EasyCo\Modules\LicenceChecker;
use EasyCo\Modules\ModulePoints;
use EasyCo\Modules\ModuleRegistry;
use EasyCo\Modules\ModuleSource;
use EasyCo\Order\Enums\OrderStatus;
use EasyCo\Payment\Contracts\PaymentRepository;
use EasyCo\Payment\Enums\PaymentStatus;
use EasyCo\Payment\Payment;
use EasyCo\Pricing\Money;
use EasyCo\Shipping\Carrier\CarrierRegistration;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Shipments\FakeVoucherGateway;
use Tests\Fixtures\Modules\FakeModule\Manifest;
use Tests\Fixtures\Modules\FakeModule\PointsProvider;

/**
 * SEC-5d: the scaffolding the module-boundary tests share (the same as ModuleApi14Test's): the fixture module installed for the courier `boxnow` with its licence,
 * a fake voucher gateway that never touches a network, and a locker order and an address order that the module's assembler can be asked about.
 * The using class needs ActsAsMailStaff, BuildsRefundableOrders, EnablesBoxNow, FakeModules, MakesLicenceKeys, MakesPickupPointOrders and RefreshDatabase.
 */
trait InstallsFakeCourierModule
{
    protected const SENDER = ['sender_name' => 'Shop Test Ltd', 'sender_phone' => '+359 2 123 4567', 'sender_email' => 'shop@example.test'];

    protected FakeVoucherGateway $gateway;

    protected function prepareCourierShop(): void
    {
        $this->resetFakeModule();
        $this->newKeyPair();
        $this->enableBoxNow();
        $this->gateway = new FakeVoucherGateway;
        $this->app->instance(CarrierRegistration::vouchersKey('boxnow'), $this->gateway);
        $settings = app(SiteSettingsRepository::class);
        $settings->set('couriers.boxnow.waybills', 'one_click');
        $settings->set('couriers.boxnow.test.origin_id', '2');
        $settings->set('couriers.boxnow.sender_name', 'Shop Test Ltd');
        $settings->set('couriers.boxnow.sender_phone', '+35921234567');
        $settings->set('couriers.boxnow.sender_email', 'shop@example.test');
    }

    protected function installCourierModule(bool $address = true): void
    {
        config(['easyco.licence_public_keys' => ['test-1' => $this->publics['test-1']], 'app.url' => 'https://shop.example.bg']);
        Manifest::$override = ['provider' => PointsProvider::class, 'requiresModuleApi' => '^1.4'];
        PointsProvider::$addressOrders = $address;
        $path = $this->fixturePath();
        $this->app->singleton(ModuleSource::class, fn () => new ComposerModuleSource(static fn (): array => [['name' => 'fixture/fake-module', 'path' => $path]]));
        $this->app->forgetInstance(ModuleRegistry::class);
        $this->app->forgetInstance(ModulePoints::class);
        $this->app->forgetScopedInstances();
        app(LicenceChecker::class)->save('fake-module', $this->key());
        $this->app->forgetScopedInstances();
        app(ModuleRegistry::class)->boot($this->app);
    }

    protected function lockerOrderId(): string
    {
        $orderId = $this->refundableOrder([['quantity' => 1, 'unit' => 2550]], status: OrderStatus::CONFIRMED, settle: false)['orderId'];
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

    /** The same order turned into a street-address order (every field the domain wants for one). */
    protected function addressOrderId(): string
    {
        $orderId = $this->lockerOrderId();
        DB::table('order_pickup_points')->where('order_id', $orderId)->delete();
        DB::table('orders')->where('id', $orderId)->update([
            'delivery_type' => 'street_address', 'pickup_point_reference' => null, 'pickup_point_name' => null, 'pickup_point_address' => null, 'pickup_point_kind' => null,
            'settlement' => null, 'city' => 'Plovdiv', 'postal_code' => '4000', 'address_line_1' => 'ul. Test 5', 'country' => 'BG',
        ]);

        return $orderId;
    }

    protected function nothingWasCreated(string $orderId): void
    {
        $this->assertSame(0, DB::table('shipments')->where('order_id', $orderId)->count(), 'no attempt row');
        $this->assertSame([], $this->gateway->creates, 'the courier is not called');
        $this->assertNull(DB::table('orders')->where('id', $orderId)->value('tracking_number'));
    }
}
