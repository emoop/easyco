<?php

namespace Tests\Feature\Security;

use App\Services\CartPricing;
use App\Services\Exceptions\CartLineNotPurchasableException;
use App\Services\Exceptions\OrderAddLineRefusedException;
use App\Services\UnpricedLines;
use App\Services\OrderAddLinePricer;
use App\Services\ProductStatusChanger;
use App\Services\SellabilityMode;
use App\Services\SellabilityPolicy;
use DateTimeImmutable;
use EasyCo\Cart\Cart;
use EasyCo\Cart\CartLine;
use EasyCo\Cart\Contracts\CartRepository;
use EasyCo\Catalog\Contracts\ProductRepository;
use EasyCo\Catalog\Enums\CatalogVisibility;
use EasyCo\Catalog\Persistence\Eloquent\VariationModel;
use EasyCo\Catalog\Product;
use EasyCo\Inventory\Contracts\StockLevelRepository;
use EasyCo\Inventory\StockLevel;
use EasyCo\Order\Persistence\Eloquent\OrderModel;
use EasyCo\Pricing\Contracts\PriceListItemRepository;
use EasyCo\Pricing\Contracts\PriceListRepository;
use EasyCo\Pricing\Enums\PriceListItemTargetType;
use EasyCo\Pricing\Enums\PriceListMode;
use EasyCo\Pricing\Money;
use EasyCo\Pricing\Price;
use EasyCo\Pricing\PriceList;
use EasyCo\Pricing\PriceListItem;
use EasyCo\Promotions\Contracts\PromotionRepository;
use EasyCo\Promotions\Enums\PromotionDiscountType;
use EasyCo\Promotions\Promotion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\ProvidesCheckoutShipping;
use Tests\TestCase;

/**
 * SEC-2 (independent review finding 2): only a product that is ON SALE can be put
 * in the cart and bought. "On sale" is ONE rule (App\Services\SellabilityPolicy):
 * the product is ACTIVE and not deleted, and its variation is effectively purchasable
 * (status ACTIVE, is_purchasable, not deleted). A HIDDEN product (catalog_visibility)
 * stays sellable: hidden from the catalog, sold by a direct link / phone order.
 *
 * The attacks: a draft product added by its (sequential) id; a product archived or
 * made draft AFTER it was put in a cart and then bought anyway; telling an existing
 * id from an unknown one by the add-to-cart answer.
 */
final class PurchasableProductTest extends TestCase
{
    use RefreshDatabase;
    use ProvidesCheckoutShipping;

    private static int $counter = 0;

    private ?PriceList $priceList = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeader('Referer', 'http://localhost/');
    }

    /** A simple product, priced 10.00 EUR, with stock; published unless told otherwise. */
    private function product(bool $publish = true, int $stock = 5, bool $hidden = false): array
    {
        $n = (string) ++self::$counter;
        $product = Product::createSimple("Sec2 Product {$n}", "SEC2-{$n}", "sec2-product-{$n}", createdAt: now()->toDateTimeImmutable());

        if ($publish) {
            $product->publish();
        }

        if ($hidden) {
            $product->setCatalogVisibility(CatalogVisibility::HIDDEN);
        } else {
            $product->setCatalogVisibility(CatalogVisibility::VISIBLE);
        }

        app(ProductRepository::class)->save($product);
        $variationId = (string) $product->variations()[0]->id();

        if ($this->priceList === null) {
            $this->priceList = PriceList::createSystemList('Regular Prices', PriceListMode::FIXED_ITEMS, priority: 0);
            app(PriceListRepository::class)->save($this->priceList);
        }

        app(PriceListItemRepository::class)->save(new PriceListItem(
            null,
            $this->priceList->id(),
            PriceListItemTargetType::VARIATION,
            $variationId,
            Price::exclusiveOfTax(Money::fromDecimal('10.00', 'EUR'), 0),
        ));

        app(StockLevelRepository::class)->save(StockLevel::forVariation($variationId, $stock));

        return ['product' => (string) $product->id(), 'variation' => $variationId];
    }

    private function add(string $variationId, int $quantity = 1)
    {
        return $this->postJson('/api/cart/lines', ['variation_id' => $variationId, 'quantity' => $quantity]);
    }

    /** @return array<string, mixed> */
    private function payload(string $cartId): array
    {
        return [
            'cart_id' => $cartId,
            'email' => 'guest@example.com',
            'recipient_first_name' => 'Guest', 'recipient_last_name' => 'Buyer',
            'phone' => '+359888000000',
            'payment_method' => 'cash_on_delivery',
            'delivery_type' => 'street_address',
            'country' => 'BG',
            'city' => 'Sofia',
            'postal_code' => '1000',
            'address_line_1' => 'Vitosha Blvd 1',
            ...$this->shippingPayload(),
        ];
    }

    private function stock(string $variationId): int
    {
        return app(StockLevelRepository::class)->findByVariationId($variationId)->quantity();
    }

    /** The checkout refused, nothing placed, no stock moved. */
    private function assertCheckoutRefused(string $cartId, string $variationId, int $stockBefore): void
    {
        $response = $this->postJson('/api/checkout', $this->payload($cartId));

        $response->assertStatus(409);
        $response->assertJsonPath('reason', 'checkout_state_changed');
        $this->assertSame(0, OrderModel::count(), 'no order is placed');
        $this->assertSame(0, DB::table('payments')->count(), 'no payment is created');
        $this->assertSame($stockBefore, $this->stock($variationId), 'no stock moved');
    }

    // ------------------------------------------------------------------ STEP 1: the attacks

    public function test_a_draft_product_cannot_be_added_to_the_cart(): void
    {
        $draft = $this->product(publish: false);

        $this->add($draft['variation'])->assertStatus(422);
        $this->assertNull($this->getJson('/api/cart')->json('cart_id'), 'no cart was created for the refused add');
    }

    public function test_a_draft_product_already_in_a_cart_cannot_be_bought(): void
    {
        // A cart that holds a draft product's line (an older or crafted cart): the checkout must refuse it.
        $draft = $this->product(publish: false);
        $token = 'sec2-guest-token';
        $cart = Cart::forGuest($token, new DateTimeImmutable('+10 days'));
        $cart->addLine(new CartLine(id: null, cartId: '', variationId: $draft['variation'], quantity: 1, priceAtAddMinor: 1000, priceAtAddCurrency: 'EUR'));
        app(CartRepository::class)->save($cart);
        $this->withSession(['cart_token' => $token]);

        $this->assertCheckoutRefused((string) $cart->id(), $draft['variation'], 5);
    }

    public function test_a_product_archived_after_it_was_added_cannot_be_bought(): void
    {
        $item = $this->product();
        $cartId = (string) $this->add($item['variation'], 2)->assertStatus(201)->json('cart_id');

        app(ProductStatusChanger::class)->archive($item['product']);

        $this->assertCheckoutRefused($cartId, $item['variation'], 5);
    }

    public function test_a_product_made_draft_after_it_was_added_cannot_be_bought(): void
    {
        $item = $this->product();
        $cartId = (string) $this->add($item['variation'], 2)->assertStatus(201)->json('cart_id');

        $product = app(ProductRepository::class)->findById($item['product']);
        app(ProductStatusChanger::class)->applyStatus($product, \EasyCo\Catalog\Enums\ProductStatus::DRAFT);
        app(ProductRepository::class)->save($product);

        $this->assertCheckoutRefused($cartId, $item['variation'], 5);
    }

    public function test_a_mixed_cart_with_a_promotion_is_refused_whole_nothing_redeemed_no_stock_moved(): void
    {
        app(PromotionRepository::class)->save(Promotion::create(code: 'SEC2TEN', discountType: PromotionDiscountType::PERCENTAGE, percentageBasisPoints: 1000));
        $kept = $this->product();
        $gone = $this->product();
        $this->add($kept['variation'], 1)->assertStatus(201);
        $cartId = (string) $this->add($gone['variation'], 1)->assertStatus(201)->json('cart_id');
        $this->putJson('/api/cart/promotion', ['code' => 'SEC2TEN'])->assertOk();

        app(ProductStatusChanger::class)->archive($gone['product']);

        $this->assertCheckoutRefused($cartId, $gone['variation'], 5);
        $this->assertSame(5, $this->stock($kept['variation']), 'the sellable line\'s stock did not move either');
        $this->assertSame(0, DB::table('promotion_redemptions')->count(), 'no promotion redeemed');
    }

    public function test_the_in_transaction_pricing_refuses_a_line_that_can_no_longer_be_bought(): void
    {
        // The authoritative check inside checkout's transaction (CartPricing, REFUSE mode), proved on its own: the
        // early check before the shipping quote cannot see a product archived between the two.
        $item = $this->product();
        $this->add($item['variation'], 1)->assertStatus(201);
        $cart = app(CartRepository::class)->findBySessionToken((string) session('cart_token'));
        app(ProductStatusChanger::class)->archive($item['product']);

        $this->expectException(CartLineNotPurchasableException::class);

        app(CartPricing::class)->price($cart, null, 'EUR', UnpricedLines::REFUSE, includeUnitCost: true);
    }

    // ------------------------------------------------------------------ STEP 3: the rule everywhere

    public function test_the_cart_marks_a_no_longer_sellable_line_unavailable_and_does_not_count_it(): void
    {
        $kept = $this->product();
        $gone = $this->product();
        $this->add($kept['variation'], 1)->assertStatus(201);
        $this->add($gone['variation'], 2)->assertStatus(201);

        app(ProductStatusChanger::class)->archive($gone['product']);

        $cart = $this->getJson('/api/cart')->assertOk();
        $lines = collect($cart->json('lines'))->keyBy('variation_id');

        $this->assertTrue($lines[$kept['variation']]['price_available']);
        $this->assertFalse($lines[$gone['variation']]['price_available'], 'the storefront shows «This item is no longer available»');
        $this->assertNull($lines[$gone['variation']]['line_total']);
        $this->assertSame(1000, $cart->json('subtotal.minor'), 'only the sellable line is payable');
        $this->assertSame(1000, $cart->json('total.minor'));
    }

    public function test_changing_the_quantity_of_a_no_longer_sellable_line_is_refused(): void
    {
        $item = $this->product();
        $this->add($item['variation'], 1)->assertStatus(201);
        app(ProductStatusChanger::class)->archive($item['product']);

        $this->patchJson('/api/cart/lines/'.$item['variation'], ['quantity' => 2])->assertStatus(422);
    }

    public function test_an_unknown_and_an_unsellable_variation_get_the_same_answer(): void
    {
        $draft = $this->product(publish: false);
        $notPurchasable = $this->product();
        VariationModel::query()->whereKey($notPurchasable['variation'])->update(['is_purchasable' => false]);
        $unknown = (string) ((int) VariationModel::withTrashed()->max('id') + 1000);

        $answers = [
            $this->add($unknown)->assertStatus(422)->json(),
            $this->add($draft['variation'])->assertStatus(422)->json(),
            $this->add($notPurchasable['variation'])->assertStatus(422)->json(),
        ];

        $this->assertSame($answers[0], $answers[1], 'unknown and draft answer the same');
        $this->assertSame($answers[0], $answers[2], 'unknown and not-purchasable answer the same');
        $this->assertStringNotContainsString($unknown, json_encode($answers[0]), 'the id is not echoed');
    }

    public function test_a_normal_active_product_is_unchanged_add_change_quantity_and_buy(): void
    {
        $item = $this->product();
        $cartId = (string) $this->add($item['variation'], 1)->assertStatus(201)->json('cart_id');
        $this->patchJson('/api/cart/lines/'.$item['variation'], ['quantity' => 3])->assertOk();

        $this->postJson('/api/checkout', $this->payload($cartId))->assertStatus(201);

        $this->assertSame(1, OrderModel::count());
        $this->assertSame(2, $this->stock($item['variation']));
    }

    public function test_a_hidden_but_active_product_stays_sellable_by_link(): void
    {
        $hidden = $this->product(hidden: true);
        $cartId = (string) $this->add($hidden['variation'], 1)->assertStatus(201)->json('cart_id');

        $this->postJson('/api/checkout', $this->payload($cartId))->assertStatus(201);
        $this->assertSame(4, $this->stock($hidden['variation']));
    }

    public function test_the_order_editor_add_uses_the_same_rule(): void
    {
        $rule = app(SellabilityPolicy::class);
        $pricer = app(OrderAddLinePricer::class);

        $active = $this->product();
        $hidden = $this->product(hidden: true);
        $draft = $this->product(publish: false);
        $archived = $this->product();
        app(ProductStatusChanger::class)->archive($archived['product']);
        $notPurchasable = $this->product();
        VariationModel::query()->whereKey($notPurchasable['variation'])->update(['is_purchasable' => false]);

        foreach ([$active, $hidden, $draft, $archived, $notPurchasable] as $item) {
            $sellable = $rule->allows($item['variation'], SellabilityMode::CART);
            $this->assertSame($sellable, $rule->allows($item['variation'], SellabilityMode::ADMIN), "the two modes agree for variation {$item['variation']}");

            try {
                $pricer->pricedChange($item['variation'], 1, 'EUR');
                $editorAccepts = true;
            } catch (OrderAddLineRefusedException) {
                $editorAccepts = false;
            }

            $cartAccepts = $this->add($item['variation'])->status() === 201;

            $this->assertSame($sellable, $editorAccepts, "order editor follows the rule for variation {$item['variation']}");
            $this->assertSame($sellable, $cartAccepts, "cart follows the rule for variation {$item['variation']}");
        }

        $this->assertTrue($rule->allows($active['variation'], SellabilityMode::CART));
        $this->assertTrue($rule->allows($hidden['variation'], SellabilityMode::CART));
        $this->assertFalse($rule->allows($draft['variation'], SellabilityMode::CART));
        $this->assertFalse($rule->allows($archived['variation'], SellabilityMode::CART));
        $this->assertFalse($rule->allows($notPurchasable['variation'], SellabilityMode::CART));
    }
}
