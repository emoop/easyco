<?php

namespace Tests\Feature\Couriers;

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
 * CHK-UX-1: a place where the chosen courier has no office / locker (or a place the search does not know). The page now says «Изберете най-близкото
 * населено място с офис» (resources/js/storefront-pickup-picker.js; driven in tests/Feature/Storefront/Js/checkout-flow.mjs). This file pins the other half:
 * the texts reach the page in bg and en, and the SERVER's answer for such an order is exactly what SEC-1 made it (no typed point while the list applies).
 */
class NoPointInPlaceTest extends TestCase
{
    use EnablesBoxNow;
    use RefreshDatabase;

    private const KEYS = ['ck_no_office_here', 'ck_no_locker_here', 'ck_has_office_here', 'ck_has_locker_here', 'ck_no_office_match', 'ck_no_locker_match', 'ck_place_failed_retry'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeader('Referer', 'http://localhost/');
        $this->enableBoxNow();
        app(SiteSettingsRepository::class)->set('site.locale', 'bg');
    }

    public function test_the_texts_exist_in_bg_and_en_and_name_the_courier_and_the_nearest_place(): void
    {
        $expected = [
            'bg' => [
                'ck_no_office_here' => 'В това населено място няма офис на :courier. Изберете най-близкото населено място с офис.',
                'ck_no_locker_here' => 'В това населено място няма автомат на :courier. Изберете най-близкото населено място с автомат.',
                'ck_has_office_here' => 'Има офис на :courier в това населено място.',
                'ck_has_locker_here' => 'Има автомат на :courier в това населено място.',
                // follow-up: a name the search does not know (a typo is never told «this place has no office»); the search failed while a list applies
                'ck_no_office_match' => 'Не намерихме населено място с офис на :courier с това име. Проверете името или изберете най-близкото населено място с офис.',
                'ck_no_locker_match' => 'Не намерихме населено място с автомат на :courier с това име. Проверете името или изберете най-близкото населено място с автомат.',
                'ck_place_failed_retry' => 'Списъкът с населени места не се зареди. Опитайте отново.',
            ],
            'en' => [
                'ck_no_office_here' => 'There is no :courier office in this place. Choose the nearest place with an office.',
                'ck_no_locker_here' => 'There is no :courier locker in this place. Choose the nearest place with a locker.',
                'ck_has_office_here' => 'There is a :courier office in this place.',
                'ck_has_locker_here' => 'There is a :courier locker in this place.',
                'ck_no_office_match' => 'We found no place with a :courier office by that name. Check the name or choose the nearest place with an office.',
                'ck_no_locker_match' => 'We found no place with a :courier locker by that name. Check the name or choose the nearest place with a locker.',
                'ck_place_failed_retry' => 'The list of places did not load. Please try again.',
            ],
        ];

        foreach ($expected as $locale => $texts) {
            foreach ($texts as $key => $text) {
                $this->assertSame($text, __('storefront.js_checkout.'.$key, [], $locale), "{$locale} {$key}");
            }

            // the sentences they replace are gone (no dead text left behind)
            foreach (['ck_place_no_kind_here', 'ck_place_no_points_here', 'ck_missing_office', 'ck_missing_locker', 'ck_other_office', 'ck_other_locker', 'ck_pick_no_match', 'ck_pick_none'] as $old) {
                $this->assertArrayNotHasKey($old, trans('storefront.js_checkout', [], $locale), "{$locale} {$old}");
            }
        }
    }

    public function test_the_texts_reach_the_checkout_page_through_the_messages_data_attributes_in_both_languages(): void
    {
        foreach (['bg', 'en'] as $locale) {
            app(SiteSettingsRepository::class)->set('site.locale', $locale);
            app()->setLocale($locale);
            $html = $this->get('/checkout')->assertOk()->getContent();

            foreach (self::KEYS as $key) {
                $attribute = 'data-m-'.str_replace('_', '-', $key).'="'.e(__('storefront.js_checkout.'.$key, [], $locale)).'"';
                $this->assertStringContainsString($attribute, $html, "{$locale} {$key}");
            }
        }

        // no inline style and no inline script was added for it (CSP)
        $script = (string) file_get_contents(base_path('resources/js/storefront-pickup-picker.js'));
        $this->assertStringContainsString("noPoint.setAttribute('role', 'status')", $script);
        $this->assertStringContainsString("noPoint.setAttribute('aria-live', 'polite')", $script);
        $this->assertStringNotContainsString('.style.', $script);
        $this->assertStringNotContainsString('innerHTML', $script);
    }

    public function test_the_server_answer_for_a_pickup_order_in_a_place_without_points_is_unchanged(): void
    {
        $methodId = $this->method();
        $plovdiv = $this->point('Пловдив');
        $cartId = $this->cart();
        $quoted = collect($this->postJson('/api/shipping/quote', ['delivery_type' => 'pickup_point', 'country' => 'BG', 'settlement' => 'Хаджидимово', 'pickup_kind' => 'locker'])
            ->assertOk()->json('methods'))->keyBy('id')->all();

        $this->assertArrayHasKey($methodId, $quoted, 'the method is still offered for the place (the page shows its list and the notice)');
        $this->assertSame('boxnow', $quoted[$methodId]['integration']['carrier'] ?? null, 'the list applies: the courier is named, nothing else');

        // 1) nothing chosen: the picker is asked for, nothing is written
        $response = $this->postJson('/api/checkout', $this->payload($cartId, $quoted, $methodId))->assertStatus(422);
        $response->assertJsonValidationErrors('pickup_point_id')->assertJsonMissingValidationErrors('pickup_point_address');
        $this->assertSame('Изберете офис или автомат от списъка.', $response->json('errors.pickup_point_id.0'));

        // 2) a typed point for the place, even marked manual: SEC-1 refuses it while the list applies
        foreach ([['pickup_point_address' => 'Хаджидимово, до общината'], ['pickup_point_manual' => true, 'pickup_point_address' => 'Хаджидимово, до общината']] as $typed) {
            $response = $this->postJson('/api/checkout', $this->payload($cartId, $quoted, $methodId, $typed))->assertStatus(422);
            $response->assertJsonValidationErrors('pickup_point_id');
            $this->assertSame('Избраният офис или автомат вече не е наличен. Моля, изберете друг.', $response->json('errors.pickup_point_id.0'));
        }

        $this->assertSame(0, DB::table('orders')->count());
        $this->assertSame(0, DB::table('payments')->count());
        $this->assertNull(DB::table('carts')->where('id', $cartId)->value('order_id'), 'the cart stays');

        // 3) the way the notice points to: a point in the nearest place WITH one, chosen from the list, is placed (priced for the POINT's place, SEC-1)
        $quotedPlovdiv = collect($this->postJson('/api/shipping/quote', ['delivery_type' => 'pickup_point', 'country' => 'BG', 'settlement' => 'Пловдив', 'pickup_kind' => 'locker'])
            ->assertOk()->json('methods'))->keyBy('id')->all();
        $this->postJson('/api/checkout', $this->payload($cartId, $quotedPlovdiv, $methodId, ['settlement' => 'Пловдив', 'pickup_point_id' => (string) $plovdiv]))
            ->assertStatus(201)->assertJsonPath('order.carrier_code', 'boxnow');
        $this->assertSame(1, DB::table('order_pickup_points')->count());
    }

    // --- fixtures (the same shape as PickupPointOrderTest) ------------------------------------------------------------------------------------------

    private function cart(): string
    {
        $product = Product::createSimple('No point product', 'NP-1', 'no-point-product', createdAt: now()->toDateTimeImmutable());
        $product->publish(); // SEC-2: only an ACTIVE product can be sold
        app(ProductRepository::class)->save($product);
        $variationId = $product->variations()[0]->id();

        $list = PriceList::createSystemList('Regular Prices', PriceListMode::FIXED_ITEMS, priority: 0);
        app(PriceListRepository::class)->save($list);
        app(PriceListItemRepository::class)->save(new PriceListItem(null, $list->id(), PriceListItemTargetType::VARIATION, $variationId, Price::exclusiveOfTax(Money::fromDecimal('10.00', 'EUR'), 0)));
        app(StockLevelRepository::class)->save(StockLevel::forVariation($variationId, 50));

        return (string) $this->postJson('/api/cart/lines', ['variation_id' => $variationId, 'quantity' => 1])->assertStatus(201)->json('cart_id');
    }

    private function method(): string
    {
        $zone = ShippingZone::create('Zone', 0, ['BG']);
        app(ShippingZoneRepository::class)->save($zone);
        $method = ShippingMethod::create((string) $zone->id(), 'Locker with list', ShippingMethodKind::FLAT, 0, true, 500, [], null, 'boxnow', false, courier: 'BOX NOW', deliveryType: ShippingDeliveryType::LOCKER, destinationScope: ShippingDestinationScope::PICKUP);
        app(ShippingMethodRepository::class)->save($method);

        return (string) $method->id();
    }

    private function point(string $settlement): int
    {
        return (int) DB::table('shipping_pickup_points')->insertGetId([
            'carrier_code' => 'boxnow', 'external_ref' => 'REF-NP', 'kind' => 'locker', 'name' => 'Locker NP', 'settlement_name' => $settlement,
            'postcode' => '4000', 'address_line' => 'ул. Тест 1', 'latitude' => 42.1354, 'longitude' => 24.7453, 'is_active' => 1,
        ]);
    }

    /** @return array<string, mixed> */
    private function payload(string $cartId, array $quoted, string $methodId, array $override = []): array
    {
        return array_merge([
            'cart_id' => $cartId, 'email' => 'guest@example.com', 'recipient_first_name' => 'Guest', 'recipient_last_name' => 'Buyer', 'phone' => '+359888000000',
            'payment_method' => 'cash_on_delivery', 'delivery_type' => 'pickup_point', 'country' => 'BG', 'settlement' => 'Хаджидимово', 'pickup_point_kind' => 'locker',
            'carrier_code' => 'BOX NOW',
            'shipping_method_id' => $methodId, 'quote_handle' => $quoted[$methodId]['handle'], 'expected_shipping_minor' => $quoted[$methodId]['price']['minor'],
        ], $override);
    }
}
