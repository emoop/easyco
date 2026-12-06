<?php

namespace Tests\Feature\Modules;

use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Settings\Contracts\SiteSettingsRepository;
use App\Shipments\ShipmentAssemblers;
use App\Shipments\ShipmentDraft;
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
use EasyCo\Shipping\Carrier\CarrierCapability;
use EasyCo\Shipping\Carrier\CarrierRegistration;
use EasyCo\Shipping\Carrier\CarrierRegistry;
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
 * MOD-4: the generic extension points X1 (a capability on an existing courier), X2 (an assembler per courier), X3 (a panel per courier), for every state the
 * module can be in: not installed, active and licensed, switched off, incompatible, unlicensed; and a module that fails inside a point. The module is the
 * fixture; its courier is `boxnow`, so the real service, assembler, block and order page run against the FAKE voucher gateway (no network).
 */
class ExtensionPointsTest extends TestCase
{
    use ActsAsMailStaff;
    use BuildsRefundableOrders;
    use EnablesBoxNow;
    use FakeModules;
    use MakesLicenceKeys;
    use MakesPickupPointOrders;
    use RefreshDatabase;

    private const SENDER = ['sender_name' => 'Shop Test Ltd', 'sender_phone' => '+359 2 123 4567', 'sender_email' => 'shop@example.test'];

    private FakeVoucherGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resetFakeModule();
        $this->newKeyPair();
        $this->enableBoxNow();
        $this->gateway = new FakeVoucherGateway;
        $this->app->instance(CarrierRegistration::vouchersKey('boxnow'), $this->gateway);
    }

    protected function tearDown(): void
    {
        $this->resetFakeModule();
        parent::tearDown();
    }

    /**
     * Installs the fixture module and boots it the way the app does. `$licensed`: a valid key is stored; `$enabled`: the switch; `$requires`: the module's range.
     */
    private function installModule(bool $licensed = true, bool $enabled = true, string $requires = '^1.2'): void
    {
        config(['easyco.module_api' => '1.2', 'easyco.licence_public_keys' => ['test-1' => $this->publics['test-1']], 'app.url' => 'https://shop.example.bg']);
        Manifest::$override = ['provider' => PointsProvider::class, 'requiresModuleApi' => $requires];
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

    // --- X1 ---------------------------------------------------------------------------------------------------------------------------

    public function test_x1_a_module_gives_an_existing_courier_a_capability(): void
    {
        $registry = $this->app->make(CarrierRegistry::class);
        $registry->register(new CarrierRegistration('fakecourier', 'Fake courier', [CarrierCapability::PICKUP]));
        PointsProvider::$capabilityFor = 'fakecourier';

        $this->assertFalse($registry->find('fakecourier')->provides(CarrierCapability::LABEL), 'before the module boots: as the courier registered itself');

        $this->installModule();

        $this->assertTrue($registry->find('fakecourier')->provides(CarrierCapability::LABEL));
        $this->assertTrue($registry->find('fakecourier')->provides(CarrierCapability::PICKUP));
    }

    #[DataProvider('offStates')]
    public function test_x1_a_module_that_is_off_or_incompatible_adds_nothing(bool $enabled, string $requires): void
    {
        $registry = $this->app->make(CarrierRegistry::class);
        $registry->register(new CarrierRegistration('fakecourier', 'Fake courier', [CarrierCapability::PICKUP]));
        PointsProvider::$capabilityFor = 'fakecourier';

        $this->installModule(enabled: $enabled, requires: $requires);

        $this->assertFalse($registry->find('fakecourier')->provides(CarrierCapability::LABEL));
    }

    /** @return array<string, array{bool, string}> */
    public static function offStates(): array
    {
        return ['switched off' => [false, '^1.2'], 'incompatible' => [true, '^2.0']];
    }

    public function test_x1_adding_a_capability_to_an_unknown_courier_is_contained_and_the_shop_boots(): void
    {
        PointsProvider::$capabilityFor = 'nosuch';

        $this->installModule();

        $this->assertFalse($this->app->make(ModulePoints::class)->isProvided(ModulePoints::ASSEMBLER, 'boxnow'), 'the module failed at its first step: it declared nothing');
        $this->get('/')->assertOk();
    }

    // --- X2 ---------------------------------------------------------------------------------------------------------------------------

    private function orderId(): string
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

    private function create(string $orderId, string $size = '2', array $input = []): ShipmentResult
    {
        $this->gateway->answerCreate(FakeVoucherGateway::created());

        return app(ShipmentService::class)->create($orderId, 'boxnow', $size, '2', self::SENDER, 7, $input);
    }

    public function test_x2_with_no_module_the_core_assembler_is_used_and_nothing_else_is_called(): void
    {
        $result = $this->create($this->orderId());

        $this->assertSame(ShipmentResult::CREATED, $result->kind);
        $this->assertSame(0, PointsProvider::$assembled);
        $this->assertFalse($this->app->make(ModulePoints::class)->isProvided(ModulePoints::ASSEMBLER, 'boxnow'));
    }

    public function test_x2_the_resolver_returns_the_core_draft_with_no_module(): void
    {
        $order = app(\EasyCo\Order\Contracts\OrderRepository::class)->findById($this->orderId());

        $draft = app(ShipmentAssemblers::class)->assemble($order, 'boxnow', '2', '2', self::SENDER, '');

        $this->assertInstanceOf(ShipmentDraft::class, $draft);
    }

    public function test_x2_a_licensed_module_assembler_is_called_with_the_panel_values_and_the_shipment_is_created(): void
    {
        $this->installModule();

        $result = $this->create($this->orderId(), '', ['weight' => '1200']);

        $this->assertSame(ShipmentResult::CREATED, $result->kind);
        $this->assertSame(1, PointsProvider::$assembled);
        $this->assertSame(['weight' => '1200'], PointsProvider::$lastInput);
    }

    /** @return array<string, array{bool, bool, string}> licensed, enabled, requires */
    public static function coreStates(): array
    {
        return [
            'switched off' => [true, false, '^1.2'],
            'incompatible' => [true, true, '^2.0'],
            'unlicensed' => [false, true, '^1.2'],
        ];
    }

    #[DataProvider('coreStates')]
    public function test_x2_a_module_that_is_off_incompatible_or_unlicensed_leaves_the_core_default_and_raises_nothing(bool $licensed, bool $enabled, string $requires): void
    {
        $this->installModule($licensed, $enabled, $requires);

        $result = $this->create($this->orderId());

        $this->assertSame(ShipmentResult::CREATED, $result->kind, 'BOX NOW works exactly as before');
        $this->assertSame(0, PointsProvider::$assembled, 'the module was never called');
    }

    #[DataProvider('failingModes')]
    public function test_x2_a_module_that_fails_inside_the_point_is_contained_and_the_core_default_is_used(string $mode): void
    {
        $this->installModule();
        PointsProvider::$assemblerMode = $mode;

        $result = $this->create($this->orderId());

        $this->assertSame(ShipmentResult::CREATED, $result->kind);
        $this->assertSame(1, PointsProvider::$assembled, 'it was called, failed, and the core assembled instead');
    }

    /** @return array<string, array{string}> */
    public static function failingModes(): array
    {
        return ['throws' => ['throw'], 'returns something that is not a draft' => ['not_a_draft'], 'a draft that cannot build its request' => ['broken_draft']];
    }

    public function test_x2_a_refusal_of_the_module_assembler_is_the_answer_not_a_failure(): void
    {
        $this->installModule();
        PointsProvider::$assemblerMode = 'refuse';
        $orderId = $this->orderId();

        $result = $this->create($orderId);

        $this->assertSame(ShipmentResult::REFUSED, $result->kind);
        $this->assertSame(ShipmentResult::REFUSAL_PHONE_INVALID, $result->code);
        $this->assertSame(0, DB::table('shipments')->where('order_id', $orderId)->count(), 'a refusal happens before any attempt row');
    }

    // --- X3 ---------------------------------------------------------------------------------------------------------------------------

    private function oneClickBoxNow(): void
    {
        $settings = app(SiteSettingsRepository::class);
        $settings->set('couriers.boxnow.waybills', 'one_click');
        $settings->set('couriers.boxnow.test.origin_id', '2');
        $settings->set('couriers.boxnow.sender_name', 'Shop Test Ltd');
        $settings->set('couriers.boxnow.sender_phone', '+35921234567');
        $settings->set('couriers.boxnow.sender_email', 'shop@example.test');
    }

    private function blockPanel(string $orderId): ?string
    {
        return app(VoucherBlock::class)->forOrder($orderId, 'boxnow', 'confirmed')['panel'];
    }

    public function test_x3_with_no_module_there_is_no_panel_and_the_size_buttons_are_drawn(): void
    {
        $this->oneClickBoxNow();
        $this->actAsPanelAdministrator();
        $orderId = $this->orderId();

        $this->assertNull($this->blockPanel($orderId));
        $html = Livewire::test(ViewOrder::class, ['record' => $orderId])->html();
        $this->assertStringContainsString('data-voucher-size-option', $html);
        $this->assertStringNotContainsString('data-voucher-panel', $html);
    }

    public function test_x3_a_licensed_module_panel_replaces_the_size_buttons_and_its_values_reach_the_assembler(): void
    {
        $this->oneClickBoxNow();
        $this->actAsPanelAdministrator();
        $this->installModule();
        $orderId = $this->orderId();
        $this->gateway->answerCreate(FakeVoucherGateway::created());

        $this->assertSame('fake-module::panel', $this->blockPanel($orderId));

        $page = Livewire::test(ViewOrder::class, ['record' => $orderId]);
        $this->assertStringContainsString('data-voucher-panel="boxnow"', $page->html());
        $this->assertStringContainsString('voucherInput.weight', $page->html());
        $this->assertStringNotContainsString('data-voucher-size-option', $page->html());

        $page->set('voucherInput', ['weight' => '900'])->call('createVoucher');

        $this->assertSame(1, DB::table('shipments')->where('order_id', $orderId)->count(), 'no size was needed: the panel is the form');
        $this->assertSame(['weight' => '900'], PointsProvider::$lastInput);
    }

    #[DataProvider('coreStates')]
    public function test_x3_a_module_that_is_off_incompatible_or_unlicensed_leaves_the_size_buttons(bool $licensed, bool $enabled, string $requires): void
    {
        $this->oneClickBoxNow();
        $this->actAsPanelAdministrator();
        $this->installModule($licensed, $enabled, $requires);
        $orderId = $this->orderId();

        $this->assertNull($this->blockPanel($orderId));
        $this->assertStringContainsString('data-voucher-size-option', Livewire::test(ViewOrder::class, ['record' => $orderId])->html());
    }

    public function test_x3_a_panel_name_that_is_not_a_view_and_a_view_that_throws_both_fall_back_to_the_size_buttons(): void
    {
        $this->oneClickBoxNow();
        $this->actAsPanelAdministrator();
        $this->installModule();
        $orderId = $this->orderId();

        PointsProvider::$panelView = 'fake-module::does-not-exist';
        $this->assertNull($this->blockPanel($orderId));

        PointsProvider::$panelView = 'fake-module::broken';
        $this->assertSame('fake-module::broken', $this->blockPanel($orderId), 'the view exists');
        $html = Livewire::test(ViewOrder::class, ['record' => $orderId])->assertOk()->html();
        $this->assertStringContainsString('data-voucher-size-option', $html, 'it threw when drawn: the order page still opens, with the size buttons');
        $this->assertStringNotContainsString('data-voucher-panel', $html);
    }
}
