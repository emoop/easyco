<?php

namespace Tests\Feature\Modules;

use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Settings\Contracts\SiteSettingsRepository;
use App\Shipments\ShipmentResult;
use App\Shipments\ShipmentService;
use App\Shipments\VoucherBlock;
use DateTimeImmutable;
use EasyCo\Modules\ComposerModuleSource;
use EasyCo\Modules\LicenceChecker;
use EasyCo\Modules\ModulePoints;
use EasyCo\Modules\ModuleRegistry;
use EasyCo\Modules\ModuleSettings;
use EasyCo\Modules\ModuleSource;
use EasyCo\Order\Enums\OrderStatus;
use EasyCo\Payment\Contracts\PaymentRepository;
use EasyCo\Payment\Enums\PaymentStatus;
use EasyCo\Payment\Payment;
use EasyCo\Pricing\Money;
use EasyCo\Shipping\Carrier\CarrierRegistration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsRefundableOrders;
use Tests\Concerns\EnablesBoxNow;
use Tests\Concerns\MakesPickupPointOrders;
use Tests\Feature\Mail\ActsAsMailStaff;
use Tests\Feature\Shipments\FakeVoucherGateway;
use Tests\Fixtures\Modules\FakeModule\Manifest;
use Tests\Fixtures\Modules\FakeModule\PointsProvider;
use Tests\Support\FakeModules;
use Tests\Support\MakesLicenceKeys;
use Tests\TestCase;

/**
 * MOD-7b (module_api 1.4): ModulePoints::ADDRESS_ORDERS makes an address order offer the courier's one-click panel; a module assembler that throws is journalled
 * (class only) and the core's assembler is still used. The module is the fixture, its courier `boxnow`; no network (the fake gateway).
 */
class ModuleApi14Test extends TestCase
{
    use ActsAsMailStaff;
    use BuildsRefundableOrders;
    use EnablesBoxNow;
    use FakeModules;
    use MakesLicenceKeys;
    use MakesPickupPointOrders;
    use RefreshDatabase;

    private const SENDER = ['sender_name' => 'Shop Test Ltd', 'sender_phone' => '+359 2 123 4567', 'sender_email' => 'shop@example.test'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->resetFakeModule();
        $this->newKeyPair();
        $this->enableBoxNow();
        $this->app->instance(CarrierRegistration::vouchersKey('boxnow'), new FakeVoucherGateway);
        $settings = app(SiteSettingsRepository::class);
        $settings->set('couriers.boxnow.waybills', 'one_click');
        $settings->set('couriers.boxnow.test.origin_id', '2');
        $settings->set('couriers.boxnow.sender_name', 'Shop Test Ltd');
        $settings->set('couriers.boxnow.sender_phone', '+35921234567');
        $settings->set('couriers.boxnow.sender_email', 'shop@example.test');
    }

    protected function tearDown(): void
    {
        $this->resetFakeModule();
        parent::tearDown();
    }

    private function installModule(bool $licensed = true, bool $enabled = true, string $requires = '^1.4', bool $address = true): void
    {
        config(['easyco.licence_public_keys' => ['test-1' => $this->publics['test-1']], 'app.url' => 'https://shop.example.bg']);
        Manifest::$override = ['provider' => PointsProvider::class, 'requiresModuleApi' => $requires];
        PointsProvider::$addressOrders = $address;
        $path = $this->fixturePath();
        $this->app->singleton(ModuleSource::class, fn () => new ComposerModuleSource(static fn (): array => [['name' => 'fixture/fake-module', 'path' => $path]]));
        $this->app->forgetInstance(ModuleRegistry::class);
        $this->app->forgetInstance(ModulePoints::class);
        $this->app->forgetScopedInstances();

        if ($licensed) {
            app(LicenceChecker::class)->save('fake-module', $this->key());
        }

        if (! $enabled) {
            app(ModuleSettings::class)->setEnabled('fake-module', false);
        }

        $this->app->forgetScopedInstances();
        app(ModuleRegistry::class)->boot($this->app);
    }

    private function lockerOrderId(): string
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
    private function addressOrderId(): string
    {
        $orderId = $this->lockerOrderId();
        DB::table('order_pickup_points')->where('order_id', $orderId)->delete();
        DB::table('orders')->where('id', $orderId)->update([
            'delivery_type' => 'street_address', 'pickup_point_reference' => null, 'pickup_point_name' => null, 'pickup_point_address' => null, 'pickup_point_kind' => null,
            'settlement' => null, 'city' => 'Plovdiv', 'postal_code' => '4000', 'address_line_1' => 'ul. Test 5', 'country' => 'BG',
        ]);

        return $orderId;
    }

    private function applies(string $orderId, string $deliveryType = 'street_address'): bool
    {
        return app(VoucherBlock::class)->appliesTo('boxnow', $deliveryType, $orderId);
    }

    // --- item 1: address orders --------------------------------------------------------------------------------------------------------

    public function test_an_address_order_shows_the_panel_when_the_module_declares_address_orders(): void
    {
        $this->installModule();
        $this->actAsPanelAdministrator();
        $orderId = $this->addressOrderId();

        $this->assertTrue($this->applies($orderId));

        $html = Livewire::test(ViewOrder::class, ['record' => $orderId])->assertOk()->html();
        $this->assertStringContainsString('data-voucher-panel="boxnow"', $html, 'the module panel is drawn for the address order');
        $this->assertStringContainsString('data-voucher-create', $html);
    }

    public function test_without_the_declaration_an_address_order_has_no_block_as_today(): void
    {
        $this->installModule(address: false);
        $this->actAsPanelAdministrator();
        $orderId = $this->addressOrderId();

        $this->assertFalse($this->applies($orderId));
        $this->assertStringNotContainsString('data-voucher-block', Livewire::test(ViewOrder::class, ['record' => $orderId])->assertOk()->html());
    }

    public function test_with_no_module_at_all_an_address_order_has_no_block(): void
    {
        $orderId = $this->addressOrderId();

        $this->assertFalse($this->applies($orderId));
    }

    /** @return array<string, array{bool, bool, string}> licensed, enabled, requires */
    public static function offStates(): array
    {
        return ['unlicensed' => [false, true, '^1.4'], 'switched off' => [true, false, '^1.4'], 'incompatible' => [true, true, '^2.0']];
    }

    #[DataProvider('offStates')]
    public function test_a_module_that_is_off_unlicensed_or_incompatible_does_not_open_address_orders(bool $licensed, bool $enabled, string $requires): void
    {
        $this->installModule($licensed, $enabled, $requires);

        $this->assertFalse($this->applies($this->addressOrderId()));
    }

    public function test_a_locker_order_is_unchanged_with_and_without_the_declaration(): void
    {
        foreach ([true, false] as $address) {
            $this->resetFakeModule();
            $this->installModule(address: $address);

            $this->assertTrue($this->applies($this->lockerOrderId(), 'pickup_point'), 'declared: '.var_export($address, true));
        }
    }

    public function test_the_point_is_a_plain_listed_constant(): void
    {
        $this->assertSame('address_orders', ModulePoints::ADDRESS_ORDERS);
    }

    // --- item 2: the journal -----------------------------------------------------------------------------------------------------------

    private function create(string $orderId): ShipmentResult
    {
        return app(ShipmentService::class)->create($orderId, 'boxnow', '2', '2', self::SENDER, 7, []);
    }

    public function test_a_failing_module_assembler_is_journalled_once_with_class_only_and_the_core_assembler_is_used(): void
    {
        app(SiteSettingsRepository::class)->set('admin.activity_log_enabled', '1');
        $this->installModule();
        PointsProvider::$assemblerMode = 'throw';
        $orderId = $this->lockerOrderId();
        $this->app->make(CarrierRegistration::vouchersKey('boxnow'))->answerCreate(FakeVoucherGateway::created());

        $result = $this->create($orderId);

        $this->assertSame(ShipmentResult::CREATED, $result->kind, 'the fallback is kept');
        $this->assertSame(1, PointsProvider::$assembled, 'the module was called and failed');
        $rows = DB::table('activity_log')->where('field', 'module_assembler_failed')->get();
        $this->assertCount(1, $rows, json_encode(DB::table('activity_log')->pluck('field')));
        $this->assertSame('order', $rows[0]->entity_type);
        $this->assertSame($orderId, (string) $rows[0]->entity_id);
        $this->assertNull($rows[0]->old_value);
        $this->assertSame('module=fake-module; carrier=boxnow; exception=RuntimeException', $rows[0]->new_value);
        $this->assertStringNotContainsString('on purpose', json_encode($rows[0]), 'the exception message is never written');
    }

    public function test_a_refusal_is_not_a_failure_and_writes_nothing(): void
    {
        app(SiteSettingsRepository::class)->set('admin.activity_log_enabled', '1');
        $this->installModule();
        PointsProvider::$assemblerMode = 'refuse';

        $this->assertSame(ShipmentResult::REFUSED, $this->create($this->lockerOrderId())->kind);
        $this->assertSame(0, DB::table('activity_log')->where('field', 'module_assembler_failed')->count());
    }

    public function test_a_module_that_works_writes_nothing(): void
    {
        app(SiteSettingsRepository::class)->set('admin.activity_log_enabled', '1');
        $this->installModule();
        $this->app->make(CarrierRegistration::vouchersKey('boxnow'))->answerCreate(FakeVoucherGateway::created());

        $this->assertSame(ShipmentResult::CREATED, $this->create($this->lockerOrderId())->kind);
        $this->assertSame(0, DB::table('activity_log')->where('field', 'module_assembler_failed')->count());
    }

    // --- item 3: the versions ---------------------------------------------------------------------------------------------------------

    /** @return array<string, array{string, bool}> */
    public static function ranges(): array
    {
        return ['^1.0' => ['^1.0', true], '^1.1' => ['^1.1', true], '^1.2' => ['^1.2', true], '^1.3' => ['^1.3', true], '^1.4' => ['^1.4', true], '^1.5' => ['^1.5', false], '^2.0' => ['^2.0', false]];
    }

    #[DataProvider('ranges')]
    public function test_the_core_accepts_modules_of_1_0_to_1_4_on_module_api_1_4(string $requires, bool $accepted): void
    {
        $this->assertTrue(version_compare((string) config('easyco.module_api').'.0', '1.4.0', '>='), 'the core is at module API 1.4 or later');
        Manifest::$override = ['requiresModuleApi' => $requires];

        $info = $this->registry(moduleApi: '1.4')->find('fake-module');

        $this->assertSame($accepted, $info->isCompatible());
    }
}
