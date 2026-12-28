<?php

namespace Tests\Feature\Couriers;

use App\Couriers\PickupPointChoice;
use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Filament\Resources\ShippingMethodResource\Pages\CreateShippingMethod;
use App\Filament\Resources\ShippingMethodResource\Pages\EditShippingMethod;
use App\Services\ShippingMethodInput;
use App\Services\ShippingMethodWriter;
use App\Settings\Contracts\SiteSettingsRepository;
use EasyCo\Catalog\Contracts\ProductRepository;
use EasyCo\Catalog\Product;
use EasyCo\Inventory\Contracts\StockLevelRepository;
use EasyCo\Inventory\StockLevel;
use EasyCo\Pricing\Contracts\PriceListItemRepository;
use EasyCo\Pricing\Contracts\PriceListRepository;
use EasyCo\Pricing\Enums\PriceListItemTargetType;
use EasyCo\Pricing\Enums\PriceListMode;
use EasyCo\Pricing\Money;
use EasyCo\Pricing\Price;
use EasyCo\Pricing\PriceList;
use EasyCo\Pricing\PriceListItem;
use EasyCo\Shipping\Contracts\ShippingMethodRepository;
use EasyCo\Shipping\Contracts\ShippingZoneRepository;
use EasyCo\Shipping\Enums\ShippingDeliveryType;
use EasyCo\Shipping\Enums\ShippingDestinationScope;
use EasyCo\Shipping\Enums\ShippingMethodKind;
use EasyCo\Shipping\ShippingMethod;
use EasyCo\Shipping\ShippingZone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Concerns\EnablesBoxNow;
use Tests\Feature\Mail\ActsAsMailStaff;
use Tests\TestCase;

/**
 * COUR-fix-3 (findings log F-003): an ADDRESS shipping method records its courier's canonical `carrier_code` too, so an address order of an Econt / Speedy
 * method names its courier (COUR-fix-2) and the order page can offer a module's one-click panel. SEC-1 safety: a courier code on an address method is a FACT
 * about the method, never a switch: no point picker, no courier map, no list-point settlement rule, the same price.
 */
class AddressMethodCarrierTest extends TestCase
{
    use ActsAsMailStaff;
    use EnablesBoxNow;
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_12_11_000002_backfill_carrier_code_on_address_shipping_methods.php';

    private static int $counter = 0;

    private ?string $zoneId = null;

    private ?PriceList $priceList = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeader('Referer', 'http://localhost/');
        app(SiteSettingsRepository::class)->set('site.locale', 'bg');
    }

    // --- fixtures -------------------------------------------------------------------------------------------------

    private function zone(): string
    {
        if ($this->zoneId === null) {
            $zone = ShippingZone::create('Zone', 0, ['BG']);
            app(ShippingZoneRepository::class)->save($zone);
            $this->zoneId = (string) $zone->id();
        }

        return $this->zoneId;
    }

    /** A FLAT method stored directly (no writer), so a checkout test controls the row exactly. */
    private function method(string $name, ?string $carrier, ?string $courier, ShippingDeliveryType $type = ShippingDeliveryType::ADDRESS): string
    {
        $scope = $type === ShippingDeliveryType::ADDRESS ? ShippingDestinationScope::ADDRESS : ShippingDestinationScope::PICKUP;
        $method = ShippingMethod::create($this->zone(), $name, ShippingMethodKind::FLAT, 0, true, 500, [], null, $carrier, false, courier: $courier, deliveryType: $type, destinationScope: $scope);
        app(ShippingMethodRepository::class)->save($method);

        return (string) $method->id();
    }

    private function storedCarrier(string $methodId): ?string
    {
        $value = DB::table('shipping_methods')->where('id', $methodId)->value('carrier_code');

        return $value === null ? null : (string) $value;
    }

    /** Econt switched on with an offerable office in Пловдив: a pickup method with Econt WOULD show its list. */
    private function econtWithAnOffice(): int
    {
        $this->enableCourier('econt');

        return (int) DB::table('shipping_pickup_points')->insertGetId([
            'carrier_code' => 'econt', 'external_ref' => '4000@1', 'kind' => 'office', 'name' => 'Econt office 1',
            'settlement_id' => null, 'settlement_name' => 'Пловдив', 'postcode' => '4000', 'address_line' => 'Street 1', 'is_active' => 1,
        ]);
    }

    private function cart(): string
    {
        self::$counter++;
        $product = Product::createSimple('F3 product '.self::$counter, 'F3-'.self::$counter, 'f3-product-'.self::$counter, createdAt: now()->toDateTimeImmutable());
        $product->publish();
        app(ProductRepository::class)->save($product);
        $variationId = $product->variations()[0]->id();

        $this->priceList ??= tap(PriceList::createSystemList('Regular Prices', PriceListMode::FIXED_ITEMS, priority: 0), fn (PriceList $list) => app(PriceListRepository::class)->save($list));
        app(PriceListItemRepository::class)->save(new PriceListItem(null, $this->priceList->id(), PriceListItemTargetType::VARIATION, $variationId, Price::exclusiveOfTax(Money::fromDecimal('10.00', 'EUR'), 0)));
        app(StockLevelRepository::class)->save(StockLevel::forVariation($variationId, 50));

        return (string) $this->postJson('/api/cart/lines', ['variation_id' => $variationId, 'quantity' => 1])->assertStatus(201)->json('cart_id');
    }

    /** @return array<string, array<string, mixed>> the street-address quote's methods by id */
    private function streetQuote(): array
    {
        return collect($this->postJson('/api/shipping/quote', ['delivery_type' => 'street_address', 'country' => 'BG', 'city' => 'Пловдив', 'postal_code' => '4000', 'settlement' => 'Пловдив'])->assertOk()->json('methods'))->keyBy('id')->all();
    }

    /** @return array<string, mixed> */
    private function streetPayload(string $cartId, string $methodId, array $quoted): array
    {
        return [
            'cart_id' => $cartId, 'email' => 'guest@example.com', 'recipient_first_name' => 'Guest', 'recipient_last_name' => 'Buyer', 'phone' => '+359888000000',
            'payment_method' => 'cash_on_delivery', 'delivery_type' => 'street_address', 'country' => 'BG', 'city' => 'Пловдив', 'postal_code' => '4000', 'address_line_1' => 'ул. Васил Левски 10',
            'shipping_method_id' => $methodId, 'quote_handle' => $quoted[$methodId]['handle'], 'expected_shipping_minor' => $quoted[$methodId]['price']['minor'],
        ];
    }

    private function streetCheckout(string $methodId, array $override = []): TestResponse
    {
        $cartId = $this->cart();

        return $this->postJson('/api/checkout', array_merge($this->streetPayload($cartId, $methodId, $this->streetQuote()), $override));
    }

    /** A checkout that names an ADDRESS method but asks for a pick-up point (a forged request: the storefront never sends it). */
    private function pickupCheckoutOnAddressMethod(string $methodId, int $pointId): TestResponse
    {
        $cartId = $this->cart();

        return $this->postJson('/api/checkout', [
            'cart_id' => $cartId, 'email' => 'guest@example.com', 'recipient_first_name' => 'Guest', 'recipient_last_name' => 'Buyer', 'phone' => '+359888000000',
            'payment_method' => 'cash_on_delivery', 'delivery_type' => 'pickup_point', 'country' => 'BG', 'settlement' => 'Пловдив', 'carrier_code' => 'econt',
            'pickup_point_id' => $pointId, 'pickup_point_kind' => 'office', 'shipping_method_id' => $methodId, 'expected_shipping_minor' => 500,
        ]);
    }

    private function runBackfill(): void
    {
        (require base_path(self::MIGRATION))->up();
    }

    // --- STEP 1 + the fix: the admin save ----------------------------------------------------------------------------

    public function test_an_econt_address_method_saved_through_the_admin_gets_carrier_code_econt(): void
    {
        $this->actAsPanelAdministrator();

        Livewire::test(CreateShippingMethod::class)
            ->fillForm(['zone_id' => $this->zone(), 'name' => 'Еконт до адрес', 'courier' => 'Еконт', 'kind' => 'flat', 'price' => '5', 'delivers_to' => 'address'])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame('econt', DB::table('shipping_methods')->where('name', 'Еконт до адрес')->value('carrier_code'));
    }

    public function test_an_edit_follows_the_courier_and_a_method_without_one_keeps_null(): void
    {
        $this->actAsPanelAdministrator();
        $id = $this->method('До адрес', null, null);

        Livewire::test(EditShippingMethod::class, ['record' => $id])->fillForm(['courier' => 'Спиди'])->call('save')->assertHasNoFormErrors();
        $this->assertSame('speedy', $this->storedCarrier($id), 'an installed courier in its bg spelling: its canonical code');

        Livewire::test(EditShippingMethod::class, ['record' => $id])->fillForm(['courier' => 'Econt'])->call('save')->assertHasNoFormErrors();
        $this->assertSame('econt', $this->storedCarrier($id), 'another spelling, the same canonical code');

        Livewire::test(EditShippingMethod::class, ['record' => $id])->fillForm(['courier' => null])->call('save')->assertHasNoFormErrors();
        $this->assertNull($this->storedCarrier($id), 'no courier: NULL');

        Livewire::test(EditShippingMethod::class, ['record' => $id])->fillForm(['courier' => 'Моят куриер'])->call('save')->assertHasNoFormErrors();
        $this->assertNull($this->storedCarrier($id), 'a courier that is not an installed one: no code is invented');
    }

    public function test_the_writer_derives_it_and_still_refuses_a_different_code_on_an_address_method(): void
    {
        $writer = app(ShippingMethodWriter::class);
        $input = fn (?string $courier, ?string $code = null) => new ShippingMethodInput(name: 'Home', kind: 'flat', price: Money::fromDecimal('5.00', 'EUR'), carrierCode: $code, courier: $courier, deliveryType: 'address', destinationScope: 'address');

        $id = (string) $writer->create($this->zone(), $input('Еконт'))->id();
        $this->assertSame('econt', $this->storedCarrier($id));

        // the stored code sent back unchanged (a caller that echoes the row) is the same fact: accepted
        $writer->update($id, $input('Еконт', 'econt'));
        $this->assertSame('econt', $this->storedCarrier($id));

        // a code that is not the courier's: the address method has no points to offer, refused as before
        try {
            $writer->update($id, $input('Еконт', 'boxnow'));
            $this->fail('a code other than the courier\'s must be refused');
        } catch (\App\Services\Exceptions\ShippingMethodInvalidException $e) {
            // the first refusal of that code, as before this change (here: BOX NOW is installed but off)
            $this->assertNotEmpty($e->errors['carrier_code']);
        }

        $this->assertSame('econt', $this->storedCarrier($id));

        // an address method with no courier: any code is refused, as before
        try {
            $writer->create($this->zone(), new ShippingMethodInput(name: 'Home 2', kind: 'flat', price: Money::fromDecimal('5.00', 'EUR'), carrierCode: 'econt', deliveryType: 'address', destinationScope: 'address'));
            $this->fail('no courier: no code');
        } catch (\App\Services\Exceptions\ShippingMethodInvalidException $e) {
            $this->assertNotEmpty($e->errors['carrier_code']);
        }

        // a NEW address method echoing its own courier's code (Econt is installed but off): accepted, it is the method's fact, not a picker
        $new = (string) $writer->create($this->zone(), $input('Econt', 'econt'))->id();
        $this->assertSame('econt', $this->storedCarrier($new));
    }

    public function test_office_and_locker_methods_are_unchanged_the_courier_name_does_not_switch_their_list_on(): void
    {
        $this->actAsPanelAdministrator();

        Livewire::test(CreateShippingMethod::class)
            ->fillForm(['zone_id' => $this->zone(), 'name' => 'Еконт до офис', 'courier' => 'Еконт', 'kind' => 'flat', 'price' => '4', 'delivers_to' => 'office'])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertNull(DB::table('shipping_methods')->where('name', 'Еконт до офис')->value('carrier_code'), 'the pickup courier stays the merchant\'s explicit choice');
    }

    // --- the back-fill ----------------------------------------------------------------------------------------------

    public function test_the_backfill_fills_null_keeps_non_null_ignores_others_and_is_idempotent(): void
    {
        $econt = $this->method('Еконт адрес', null, 'Еконт');
        $speedy = $this->method('Speedy address', null, 'Speedy');
        $patched = $this->method('Ръчно', null, 'Еконт');
        DB::table('shipping_methods')->where('id', $patched)->update(['carrier_code' => 'boxnow']); // a hand-patched value, even a "wrong" one, is never overwritten
        $none = $this->method('Без куриер', null, null);
        $unknown = $this->method('Собствен', null, 'Моят куриер');
        $office = $this->method('Еконт офис', null, 'Еконт', ShippingDeliveryType::OFFICE);
        $legacy = $this->method('Стар адрес', null, 'Спиди');
        DB::table('shipping_methods')->where('id', $legacy)->update(['delivery_type' => null]); // no label, address scope only: still an address method

        $this->runBackfill();
        $after = DB::table('shipping_methods')->orderBy('id')->pluck('carrier_code', 'id')->all();

        $this->assertSame('econt', $after[$econt]);
        $this->assertSame('speedy', $after[$speedy]);
        $this->assertSame('boxnow', $after[$patched]);
        $this->assertNull($after[$none]);
        $this->assertNull($after[$unknown]);
        $this->assertNull($after[$office], 'a pickup method is not touched');
        $this->assertSame('speedy', $after[$legacy]);

        $this->runBackfill();
        $this->assertSame($after, DB::table('shipping_methods')->orderBy('id')->pluck('carrier_code', 'id')->all(), 'idempotent');
    }

    // --- SEC-1 safety: the checkout -------------------------------------------------------------------------------

    public function test_an_address_method_with_a_courier_shows_no_picker_and_costs_the_same(): void
    {
        $this->econtWithAnOffice();
        $with = $this->method('Еконт до адрес', 'econt', 'Еконт');
        $without = $this->method('Еконт до адрес (без код)', null, 'Еконт');
        $this->cart();

        $quoted = $this->streetQuote();
        $this->assertNull($quoted[$with]['integration'], 'no picker, no map');
        $this->assertSame($quoted[$without]['price'], $quoted[$with]['price'], 'the same price as before');

        $all = collect($this->postJson('/api/shipping/quote', ['delivery_type' => 'all', 'country' => 'BG', 'settlement' => 'Пловдив', 'postal_code' => '4000', 'city' => 'Пловдив'])->assertOk()->json('methods'))->keyBy('id');
        $this->assertNull($all[$with]['integration'], 'the all-kinds quote: no integration either');

        $choice = app(PickupPointChoice::class);
        $this->assertNull($choice->pickerCarrier($with), 'the server\'s own picker rule');
        $this->assertSame($choice->typedPointFacts($without), $choice->typedPointFacts($with), 'a typed point on it: the facts of an address method without a code');
    }

    public function test_the_address_order_records_econt_and_the_admin_shows_the_courier(): void
    {
        $this->econtWithAnOffice();
        $id = $this->method('Еконт до адрес', 'econt', 'Еконт');

        $this->streetCheckout($id)->assertStatus(201)->assertJsonPath('order.carrier_code', 'econt')->assertJsonPath('shipping.amount_minor', 500);
        $this->assertSame('econt', DB::table('orders')->value('carrier_code'));
        $this->assertSame(0, DB::table('order_pickup_points')->count(), 'no point snapshot');

        $this->actAsPanelAdministrator();
        Livewire::test(ViewOrder::class, ['record' => (string) DB::table('orders')->value('id')])->assertOk()->assertSee('Еконт');
    }

    public function test_pickup_fields_on_an_address_method_are_answered_exactly_as_without_a_courier(): void
    {
        $point = $this->econtWithAnOffice();
        $with = $this->method('Еконт до адрес', 'econt', 'Еконт');
        $without = $this->method('Еконт до адрес (без код)', null, 'Еконт');

        // street address + pick-up fields: the request rules answer, the same for both
        $a = $this->streetCheckout($with, ['pickup_point_id' => $point, 'pickup_point_reference' => '4000@1']);
        $b = $this->streetCheckout($without, ['pickup_point_id' => $point, 'pickup_point_reference' => '4000@1']);
        $this->assertSame([$b->status(), array_keys((array) $b->json('errors'))], [$a->status(), array_keys((array) $a->json('errors'))]);

        // a forged pick-up request naming the address method: the same answer as for an address method without a courier, never the list
        $a = $this->pickupCheckoutOnAddressMethod($with, $point);
        $b = $this->pickupCheckoutOnAddressMethod($without, $point);
        $this->assertSame($b->status(), $a->status());
        $this->assertSame($b->json('errors'), $a->json('errors'));
        $this->assertSame($b->json('code'), $a->json('code'));
        $this->assertSame(0, DB::table('orders')->count(), 'nothing is placed');
    }
}
