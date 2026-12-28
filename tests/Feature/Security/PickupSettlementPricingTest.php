<?php

namespace Tests\Feature\Security;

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
use Tests\Concerns\EnablesBoxNow;
use Tests\TestCase;

/**
 * SEC-1: a pickup point chosen from the courier's list is priced by ITS OWN settlement (our table), never the one the client typed;
 * and the courier / kind of a pickup order are the method's, never the client's, while the list really applies.
 */
class PickupSettlementPricingTest extends TestCase
{
    use EnablesBoxNow;
    use RefreshDatabase;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeader('Referer', 'http://localhost/');
        $this->enableBoxNow();
        app(SiteSettingsRepository::class)->set('site.locale', 'bg');
    }

    private function cart(): string
    {
        $product = Product::createSimple('Sec product', 'SEC-1', 'sec-product', createdAt: now()->toDateTimeImmutable());
        $product->publish(); // SEC-2: only an ACTIVE product can be sold
        app(ProductRepository::class)->save($product);
        $variationId = $product->variations()[0]->id();

        $list = PriceList::createSystemList('Regular Prices', PriceListMode::FIXED_ITEMS, priority: 0);
        app(PriceListRepository::class)->save($list);
        app(PriceListItemRepository::class)->save(new PriceListItem(null, $list->id(), PriceListItemTargetType::VARIATION, $variationId, Price::exclusiveOfTax(Money::fromDecimal('10.00', 'EUR'), 0)));
        app(StockLevelRepository::class)->save(StockLevel::forVariation($variationId, 50));

        return (string) $this->postJson('/api/cart/lines', ['variation_id' => $variationId, 'quantity' => 1])->assertStatus(201)->json('cart_id');
    }

    private function zoneMethod(string $zoneName, int $order, ?array $settlements, int $minor, ?string $carrier = 'boxnow', string $name = 'Locker'): string
    {
        $zone = ShippingZone::create($zoneName, $order, ['BG'], $settlements);
        app(ShippingZoneRepository::class)->save($zone);

        $method = ShippingMethod::create((string) $zone->id(), $name, ShippingMethodKind::FLAT, 0, true, $minor, [], null, $carrier, false, courier: 'BOX NOW', deliveryType: ShippingDeliveryType::LOCKER, destinationScope: ShippingDestinationScope::PICKUP);
        app(ShippingMethodRepository::class)->save($method);

        return (string) $method->id();
    }

    private function point(string $carrier, string $settlement, string $kind = 'locker'): int
    {
        $this->seq++;

        return (int) DB::table('shipping_pickup_points')->insertGetId([
            'carrier_code' => $carrier, 'external_ref' => 'REF'.$this->seq, 'kind' => $kind, 'name' => 'Point '.$this->seq, 'settlement_name' => $settlement,
            'postcode' => '9000', 'address_line' => 'ул. Тест '.$this->seq, 'latitude' => 42.1, 'longitude' => 24.7, 'is_active' => 1,
        ]);
    }

    /** @return array<string, mixed> */
    private function quote(string $settlement): array
    {
        return collect($this->postJson('/api/shipping/quote', ['delivery_type' => 'pickup_point', 'country' => 'BG', 'settlement' => $settlement, 'pickup_kind' => 'locker'])->assertOk()->json('methods'))->keyBy('id')->all();
    }

    private function payload(string $cartId, array $quoted, string $methodId, array $override = []): array
    {
        return array_merge([
            'cart_id' => $cartId, 'email' => 'guest@example.com', 'recipient_first_name' => 'Guest', 'recipient_last_name' => 'Buyer', 'phone' => '+359888000000',
            'payment_method' => 'cash_on_delivery', 'delivery_type' => 'pickup_point', 'country' => 'BG', 'settlement' => 'София', 'pickup_point_kind' => 'locker',
            'carrier_code' => 'BOX NOW',
            'shipping_method_id' => $methodId, 'quote_handle' => $quoted[$methodId]['handle'], 'expected_shipping_minor' => $quoted[$methodId]['price']['minor'],
        ], $override);
    }

    public function test_a_point_in_another_settlement_is_never_shipped_at_the_price_of_the_settlement_the_client_typed(): void
    {
        $cartId = $this->cart();
        $cheap = $this->zoneMethod('Sofia', 0, ['София'], 0);
        $this->zoneMethod('Country', 1, null, 1000);
        $varna = $this->point('boxnow', 'Варна');
        $quoted = $this->quote('София');
        $this->assertSame(0, $quoted[$cheap]['price']['minor'], 'the quote for Sofia is free');

        $response = $this->postJson('/api/checkout', $this->payload($cartId, $quoted, $cheap, ['pickup_point_id' => (string) $varna, 'settlement' => 'София']));

        $this->assertContains($response->status(), [409, 422], 'refused, never 201 at the cheap price: '.$response->getContent());
        $this->assertSame(0, DB::table('orders')->count());
        $this->assertSame(0, DB::table('order_pickup_points')->count());
    }

    public function test_the_order_settlement_comes_from_the_point_and_agrees_with_the_snapshot(): void
    {
        $cartId = $this->cart();
        $id = $this->zoneMethod('Country', 1, null, 500);
        $varna = $this->point('boxnow', 'Варна');
        $quoted = $this->quote('Варна');

        $this->postJson('/api/checkout', $this->payload($cartId, $quoted, $id, ['pickup_point_id' => (string) $varna, 'settlement' => 'Пловдив']))->assertStatus(201);

        $this->assertSame('Варна', DB::table('orders')->value('settlement'));
        $this->assertSame('Варна', DB::table('order_pickup_points')->value('settlement_name'));
    }

    public function test_a_manual_entry_is_refused_while_the_list_applies_and_the_couriers_cannot_be_swapped(): void
    {
        $cartId = $this->cart();
        $id = $this->zoneMethod('Country', 1, null, 500);
        $this->point('boxnow', 'Варна');
        $quoted = $this->quote('Варна');

        $response = $this->postJson('/api/checkout', $this->payload($cartId, $quoted, $id, [
            'settlement' => 'Варна', 'pickup_point_manual' => true, 'pickup_point_address' => 'Speedy office, anywhere', 'carrier_code' => 'speedy',
        ]));

        $response->assertStatus(422)->assertJsonValidationErrors('pickup_point_id');
        $this->assertSame(0, DB::table('orders')->count());
    }

    public function test_a_list_point_order_always_records_the_methods_courier(): void
    {
        $cartId = $this->cart();
        $id = $this->zoneMethod('Country', 1, null, 500);
        $point = $this->point('boxnow', 'Варна');
        $quoted = $this->quote('Варна');

        $this->postJson('/api/checkout', $this->payload($cartId, $quoted, $id, ['pickup_point_id' => (string) $point, 'settlement' => 'Варна', 'carrier_code' => 'speedy']))->assertStatus(201);

        $this->assertSame('boxnow', DB::table('orders')->value('carrier_code'));
    }

    public function test_a_manual_entry_still_works_when_the_list_is_genuinely_unavailable(): void
    {
        $cartId = $this->cart();
        $id = $this->zoneMethod('Country', 1, null, 500);
        // no point at all: the list is not available for this courier
        $quoted = $this->quote('Варна');

        $this->postJson('/api/checkout', $this->payload($cartId, $quoted, $id, ['settlement' => 'Варна', 'pickup_point_manual' => true, 'pickup_point_address' => 'My own text', 'carrier_code' => 'speedy']))->assertStatus(201);
        $this->assertSame('boxnow', DB::table('orders')->value('carrier_code'), 'the courier is the method\'s even for a typed point');
    }

    public function test_a_method_without_a_courier_code_never_stores_the_clients_courier_and_the_typed_text_stays_free_text(): void
    {
        $cartId = $this->cart();
        $id = $this->zoneMethod('Country', 1, null, 500, null, 'Free text locker');
        $quoted = $this->quote('Варна');

        $this->postJson('/api/checkout', $this->payload($cartId, $quoted, $id, [
            'settlement' => 'Варна', 'pickup_point_manual' => true, 'pickup_point_address' => 'Speedy office, Vitosha 1', 'carrier_code' => 'speedy', 'pickup_point_kind' => 'locker',
        ]))->assertStatus(201);

        $this->assertSame('BOX NOW', DB::table('orders')->value('carrier_code'), 'the courier is the merchant\'s label of the method, never the client\'s `speedy`');
        $this->assertSame('locker', DB::table('orders')->value('pickup_point_kind'), 'a method without a courier code keeps the kind the customer chose');
        $this->assertSame('Speedy office, Vitosha 1', DB::table('orders')->value('pickup_point_address'));
    }

    public function test_a_kind_claim_on_a_method_with_a_courier_code_is_never_priced_cheaper_than_unspecified_when_the_list_is_unavailable(): void
    {
        $cartId = $this->cart();
        $zone = ShippingZone::create('Country', 1, ['BG']);
        app(ShippingZoneRepository::class)->save($zone);
        // a courier code, but its list is not available (no point in our table): a typed point; free above 5.00 for LOCKERS only, the method serves both kinds
        $method = ShippingMethod::create((string) $zone->id(), 'Pickup', ShippingMethodKind::FLAT, 0, true, 500, [], 500, 'boxnow', false, courier: 'BOX NOW', destinationScope: ShippingDestinationScope::PICKUP, freeDestinations: [ShippingDeliveryType::LOCKER]);
        app(ShippingMethodRepository::class)->save($method);
        $id = (string) $method->id();
        $quoted = $this->quote('Варна');
        $this->assertSame(0, $quoted[$id]['price']['minor'], 'a locker is free');

        $response = $this->postJson('/api/checkout', $this->payload($cartId, $quoted, $id, ['settlement' => 'Варна', 'pickup_point_address' => 'My own text', 'pickup_point_kind' => 'locker']));

        $this->assertContains($response->status(), [409, 422], 'a typed point is priced as unspecified, not as the cheap kind: '.$response->getContent());
        $this->assertSame(0, DB::table('orders')->count());
    }

    public function test_a_method_without_a_courier_code_keeps_the_kind_the_customer_chose_priced_as_quoted(): void
    {
        $cartId = $this->cart();
        $zone = ShippingZone::create('Country', 1, ['BG']);
        app(ShippingZoneRepository::class)->save($zone);
        $method = ShippingMethod::create((string) $zone->id(), 'Pickup', ShippingMethodKind::FLAT, 0, true, 500, [], 500, null, false, courier: 'X', destinationScope: ShippingDestinationScope::PICKUP, freeDestinations: [ShippingDeliveryType::LOCKER]);
        app(ShippingMethodRepository::class)->save($method);
        $id = (string) $method->id();
        $quoted = $this->quote('Варна');
        $this->assertSame(0, $quoted[$id]['price']['minor']);

        $this->postJson('/api/checkout', $this->payload($cartId, $quoted, $id, ['settlement' => 'Варна', 'pickup_point_address' => 'My own text', 'pickup_point_kind' => 'locker', 'carrier_code' => 'speedy']))
            ->assertStatus(201)->assertJsonPath('shipping.amount_minor', 0);

        $this->assertSame('locker', DB::table('orders')->value('pickup_point_kind'));
        $this->assertSame('X', DB::table('orders')->value('carrier_code'), 'the courier is the method\'s label, never the client\'s');
    }
}
