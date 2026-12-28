<?php

namespace Tests\Feature\Couriers;

use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Settings\Contracts\SiteSettingsRepository;
use App\Shipments\ShipmentResult;
use App\Shipments\ShipmentService;
use App\Shipments\VoucherBlock;
use App\Shipments\VoucherMessages;
use DateTimeImmutable;
use EasyCo\Catalog\Contracts\ProductRepository;
use EasyCo\Catalog\Product;
use EasyCo\Inventory\Contracts\StockLevelRepository;
use EasyCo\Inventory\StockLevel;
use EasyCo\Modules\ComposerModuleSource;
use EasyCo\Modules\LicenceChecker;
use EasyCo\Modules\ModulePoints;
use EasyCo\Modules\ModuleRegistry;
use EasyCo\Modules\ModuleSource;
use EasyCo\Order\Enums\OrderStatus;
use EasyCo\Payment\Contracts\PaymentRepository;
use EasyCo\Payment\Enums\PaymentStatus;
use EasyCo\Payment\Payment;
use EasyCo\Pricing\Contracts\PriceListItemRepository;
use EasyCo\Pricing\Contracts\PriceListRepository;
use EasyCo\Pricing\Enums\PriceListItemTargetType;
use EasyCo\Pricing\Enums\PriceListMode;
use EasyCo\Pricing\Money;
use EasyCo\Pricing\Price;
use EasyCo\Pricing\PriceList;
use EasyCo\Pricing\PriceListItem;
use EasyCo\Shipping\Carrier\CarrierRegistration;
use EasyCo\Shipping\Carrier\ShipmentOutcome;
use EasyCo\Shipping\Contracts\ShippingMethodRepository;
use EasyCo\Shipping\Contracts\ShippingZoneRepository;
use EasyCo\Shipping\Enums\ShippingDeliveryType;
use EasyCo\Shipping\Enums\ShippingDestinationScope;
use EasyCo\Shipping\Enums\ShippingMethodKind;
use EasyCo\Shipping\ShippingMethod;
use EasyCo\Shipping\ShippingZone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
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
 * COUR-fix-2: a street-address order records the courier of the shipping method the customer chose (the SERVER's fact, never the client's), so the order page
 * can offer a module's one-click panel for it (module_api 1.4, ModulePoints::ADDRESS_ORDERS). And a gateway's `sender_missing` is told with the core's text.
 */
class AddressOrderCourierTest extends TestCase
{
    use ActsAsMailStaff;
    use BuildsRefundableOrders;
    use EnablesBoxNow;
    use FakeModules;
    use MakesLicenceKeys;
    use MakesPickupPointOrders;
    use RefreshDatabase;

    private static int $counter = 0;

    private ?string $zoneId = null;

    private ?PriceList $priceList = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeader('Referer', 'http://localhost/');
        $this->resetFakeModule();
        $this->newKeyPair();
        $this->enableBoxNow();
        $settings = app(SiteSettingsRepository::class);
        $settings->set('site.locale', 'bg');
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

    // --- fixtures -------------------------------------------------------------------------------------------------

    private function cart(): string
    {
        self::$counter++;
        $product = Product::createSimple('Addr product '.self::$counter, 'AD-'.self::$counter, 'addr-product-'.self::$counter, createdAt: now()->toDateTimeImmutable());
        $product->publish(); // SEC-2: only an ACTIVE product can be sold
        app(ProductRepository::class)->save($product);
        $variationId = $product->variations()[0]->id();

        $this->priceList ??= tap(PriceList::createSystemList('Regular Prices', PriceListMode::FIXED_ITEMS, priority: 0), fn (PriceList $list) => app(PriceListRepository::class)->save($list));
        $list = $this->priceList;
        app(PriceListItemRepository::class)->save(new PriceListItem(null, $list->id(), PriceListItemTargetType::VARIATION, $variationId, Price::exclusiveOfTax(Money::fromDecimal('10.00', 'EUR'), 0)));
        app(StockLevelRepository::class)->save(StockLevel::forVariation($variationId, 50));

        return (string) $this->postJson('/api/cart/lines', ['variation_id' => $variationId, 'quantity' => 1])->assertStatus(201)->json('cart_id');
    }

    private function method(string $name, ?string $carrier): string
    {
        if ($this->zoneId === null) {
            $zone = ShippingZone::create('Zone', 0, ['BG']);
            app(ShippingZoneRepository::class)->save($zone);
            $this->zoneId = (string) $zone->id();
        }

        $method = ShippingMethod::create($this->zoneId, $name, ShippingMethodKind::FLAT, 0, true, 500, [], null, $carrier, false, courier: $carrier === null ? null : 'BOX NOW', deliveryType: ShippingDeliveryType::ADDRESS, destinationScope: ShippingDestinationScope::ADDRESS);
        app(ShippingMethodRepository::class)->save($method);

        return (string) $method->id();
    }

    /** POST /api/checkout for a street address with the given method, a REAL quote first. */
    private function checkout(string $methodId, array $override = []): \Illuminate\Testing\TestResponse
    {
        $cartId = $this->cart();
        $quoted = collect($this->postJson('/api/shipping/quote', ['delivery_type' => 'street_address', 'country' => 'BG', 'city' => 'Пловдив', 'postal_code' => '4000', 'settlement' => 'Пловдив'])->assertOk()->json('methods'))->keyBy('id');

        return $this->postJson('/api/checkout', array_merge([
            'cart_id' => $cartId, 'email' => 'guest@example.com', 'recipient_first_name' => 'Guest', 'recipient_last_name' => 'Buyer', 'phone' => '+359888000000',
            'payment_method' => 'cash_on_delivery', 'delivery_type' => 'street_address', 'country' => 'BG', 'city' => 'Пловдив', 'postal_code' => '4000', 'address_line_1' => 'ул. Васил Левски 10',
            'shipping_method_id' => $methodId, 'quote_handle' => $quoted[$methodId]['handle'], 'expected_shipping_minor' => $quoted[$methodId]['price']['minor'],
        ], $override));
    }

    private function storedCourier(): ?string
    {
        return DB::table('orders')->orderByDesc('created_at')->value('carrier_code');
    }

    // --- the order records the method's courier ---------------------------------------------------------------------

    public function test_an_address_order_records_the_courier_of_the_chosen_method(): void
    {
        $id = $this->method('До адрес с BOX NOW', 'boxnow');

        $this->checkout($id)->assertStatus(201)->assertJsonPath('order.carrier_code', 'boxnow');

        $this->assertSame('boxnow', $this->storedCourier());
    }

    public function test_a_method_without_a_courier_leaves_it_null_as_before(): void
    {
        $id = $this->method('Собствена доставка', null);

        $this->checkout($id)->assertStatus(201)->assertJsonPath('order.carrier_code', null);

        $this->assertNull($this->storedCourier());
    }

    public function test_the_client_cannot_set_it_and_the_prohibition_stays(): void
    {
        $withCourier = $this->method('До адрес с BOX NOW', 'boxnow');

        $this->checkout($withCourier, ['carrier_code' => 'speedy'])->assertStatus(422)->assertJsonValidationErrors('carrier_code');
        $this->assertSame(0, DB::table('orders')->count(), 'nothing is placed');

        $none = $this->method('Собствена доставка', null);
        $this->checkout($none, ['carrier_code' => 'boxnow'])->assertStatus(422)->assertJsonValidationErrors('carrier_code');
        $this->assertSame(0, DB::table('orders')->count());
    }

    // --- the panel follows ------------------------------------------------------------------------------------------

    private function installModule(bool $address = true): void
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

    public function test_the_panel_shows_for_a_placed_address_order_when_a_usable_module_declares_address_orders(): void
    {
        $this->installModule();
        $this->app->instance(CarrierRegistration::vouchersKey('boxnow'), new FakeVoucherGateway);
        $this->actAsPanelAdministrator();
        $this->checkout($this->method('До адрес с BOX NOW', 'boxnow'))->assertStatus(201);
        $orderId = (string) DB::table('orders')->value('id');
        DB::table('orders')->where('id', $orderId)->update(['status' => OrderStatus::CONFIRMED->value]);

        $this->assertTrue(app(VoucherBlock::class)->appliesTo($this->storedCourier(), 'street_address', $orderId));
        $this->assertStringContainsString('data-voucher-panel="boxnow"', Livewire::test(ViewOrder::class, ['record' => $orderId])->assertOk()->html());
    }

    public function test_the_panel_stays_hidden_without_the_declaration_and_without_a_courier(): void
    {
        $this->installModule(address: false);
        $this->actAsPanelAdministrator();
        $this->checkout($this->method('До адрес с BOX NOW', 'boxnow'))->assertStatus(201);
        $withCourier = (string) DB::table('orders')->value('id');
        $this->assertFalse(app(VoucherBlock::class)->appliesTo('boxnow', 'street_address', $withCourier), 'module does not declare address orders');

        $this->resetFakeModule();
        $this->installModule();
        $this->checkout($this->method('Собствена доставка', null))->assertStatus(201);
        $plain = (string) DB::table('orders')->orderByDesc('created_at')->orderByDesc('id')->value('id');
        $this->assertNull(DB::table('orders')->where('id', $plain)->value('carrier_code'));
        $this->assertStringNotContainsString('data-voucher-block', Livewire::test(ViewOrder::class, ['record' => $plain])->assertOk()->html());
    }

    // --- a gateway's sender_missing is the core's text ----------------------------------------------------------------

    public function test_a_gateway_sender_missing_is_shown_with_the_core_text_not_the_generic_one(): void
    {
        $this->installModule();
        $this->actAsPanelAdministrator();
        $gateway = new FakeVoucherGateway;
        $this->app->instance(CarrierRegistration::vouchersKey('boxnow'), $gateway);
        $gateway->answerCreate(ShipmentOutcome::failed('sender_missing', null, 400));
        $orderId = $this->lockerOrderId();

        $result = app(ShipmentService::class)->create($orderId, 'boxnow', '2', '2', ['sender_name' => 'Shop Test Ltd', 'sender_phone' => '+359 2 123 4567', 'sender_email' => 'shop@example.test'], 7, []);

        $this->assertSame(ShipmentResult::FAILED, $result->kind);
        $this->assertSame('sender_missing', $result->code);

        foreach (['bg', 'en'] as $locale) {
            app()->setLocale($locale);
            $text = VoucherMessages::reason('sender_missing', 'boxnow');
            $generic = VoucherMessages::reason('generic', 'boxnow');

            $this->assertNotSame($generic, $text, $locale);
            $this->assertStringContainsString($text, VoucherMessages::forResult($result, 'boxnow'), $locale.': the toast');
            $this->assertStringContainsString(e($text), Livewire::test(ViewOrder::class, ['record' => $orderId])->assertOk()->html(), $locale.': the stored failure on the order page');
        }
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
}
