<?php

namespace Tests\Feature;

use DateTimeImmutable;
use EasyCo\Account\Account;
use EasyCo\Account\Contracts\AccountRepository;
use EasyCo\Account\Contracts\PasswordHasher;
use EasyCo\Account\Persistence\Eloquent\AccountModel;
use EasyCo\Cart\Cart;
use EasyCo\Cart\CartLine;
use EasyCo\Cart\Contracts\CartRepository;
use EasyCo\Catalog\Contracts\ProductRepository;
use EasyCo\Catalog\Enums\CatalogVisibility;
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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ProvidesCheckoutShipping;
use Tests\TestCase;

/**
 * VAL-4a: every path a quantity takes into a cart goes through the one factory (App\Services\Quantities): add, change, the guest-cart merge, a cart read from storage and checkout.
 * A quantity is whole digits, and one line never holds more than the cart line cap (99).
 */
class CartQuantityCapTest extends TestCase
{
    use ProvidesCheckoutShipping;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeader('Referer', 'http://localhost/');
    }

    /** A published simple product priced 10.00 EUR with plenty of stock. */
    private function variationId(int $stock = 500): string
    {
        $product = Product::createSimple('Capped', 'SKU-CAP', 'capped', createdAt: now()->toDateTimeImmutable());
        $product->publish();
        $product->setCatalogVisibility(CatalogVisibility::VISIBLE);
        app(ProductRepository::class)->save($product);
        $variationId = $product->variations()[0]->id();

        app(StockLevelRepository::class)->save(StockLevel::forVariation($variationId, $stock));

        $list = PriceList::createSystemList('Regular Prices', PriceListMode::FIXED_ITEMS, priority: 0);
        app(PriceListRepository::class)->save($list);
        app(PriceListItemRepository::class)->save(new PriceListItem(
            null,
            $list->id(),
            PriceListItemTargetType::VARIATION,
            $variationId,
            Price::exclusiveOfTax(Money::fromDecimal('10.00', 'EUR'), 0),
        ));

        return $variationId;
    }

    /** @return array<string, array{0: mixed}> */
    public static function notQuantities(): array
    {
        return ['a decimal text' => ['1.5'], 'a decimal number' => [1.5], 'an exponent' => ['1e2'], 'zero' => [0], 'negative' => ['-1'], 'a word' => ['two'], 'a list' => [[1]], 'true' => [true]];
    }

    #[DataProvider('notQuantities')]
    public function test_add_refuses_what_is_not_a_quantity(mixed $quantity): void
    {
        $variationId = $this->variationId();

        $this->postJson('/api/cart/lines', ['variation_id' => $variationId, 'quantity' => $quantity])
            ->assertStatus(422)->assertJsonValidationErrors('quantity');

        $this->assertSame(0, DB::table('cart_lines')->count());
    }

    #[DataProvider('notQuantities')]
    public function test_a_change_refuses_what_is_not_a_quantity(mixed $quantity): void
    {
        $variationId = $this->variationId();
        $this->postJson('/api/cart/lines', ['variation_id' => $variationId, 'quantity' => 3])->assertStatus(201);

        $this->patchJson("/api/cart/lines/{$variationId}", ['quantity' => $quantity])->assertStatus(422)->assertJsonValidationErrors('quantity');

        $this->assertSame(3, (int) DB::table('cart_lines')->value('quantity'));
    }

    public function test_digits_with_spaces_around_are_a_quantity(): void
    {
        $variationId = $this->variationId();

        $this->postJson('/api/cart/lines', ['variation_id' => $variationId, 'quantity' => ' 2 '])->assertStatus(201)->assertJsonPath('lines.0.quantity', 2);
    }

    public function test_the_login_merge_never_takes_a_line_above_the_cap(): void
    {
        $variationId = $this->variationId();

        $account = Account::register(\EasyCo\Values\EmailAddress::from('cap@example.com'), app(PasswordHasher::class)->hash('password123'));
        app(AccountRepository::class)->save($account);
        AccountModel::whereKey($account->id())->update(['email_verified_at' => now()]);

        $accountCart = Cart::forAccount($account->id(), new DateTimeImmutable('+30 days'));
        $accountCart->addLine(new CartLine(null, '', $variationId, 99));
        app(CartRepository::class)->save($accountCart);

        $this->postJson('/api/cart/lines', ['variation_id' => $variationId, 'quantity' => 99])->assertStatus(201);
        $this->postJson('/api/account/login', ['email' => 'cap@example.com', 'password' => 'password123'])->assertStatus(200);

        $this->assertSame([99], DB::table('cart_lines')->pluck('quantity')->map(fn ($q): int => (int) $q)->all(), 'one line, capped, the guest cart gone');
        $this->getJson('/api/cart')->assertOk()->assertJsonPath('lines.0.quantity', 99);
    }

    /** A line an older version stored above the cap (the merge did) is read as the cap: on the cart page and on the order. */
    public function test_a_stored_line_above_the_cap_is_read_and_ordered_as_the_cap(): void
    {
        $variationId = $this->variationId();
        $cartId = (string) $this->postJson('/api/cart/lines', ['variation_id' => $variationId, 'quantity' => 1])->assertStatus(201)->json('cart_id');
        DB::table('cart_lines')->update(['quantity' => 198]);

        $this->getJson('/api/cart')->assertOk()->assertJsonPath('lines.0.quantity', 99)->assertJsonPath('total.minor', 99 * 1000);
        $this->assertSame(99, app(CartRepository::class)->findById($cartId)->lines()[0]->quantity());

        $this->postJson('/api/checkout', [
            'cart_id' => $cartId,
            'email' => 'guest@example.com',
            'recipient_first_name' => 'Guest', 'recipient_last_name' => 'Buyer',
            'phone' => '+359888000000',
            'payment_method' => 'cash_on_delivery',
            'delivery_type' => 'street_address',
            'country' => 'BG', 'city' => 'Sofia', 'postal_code' => '1000', 'address_line_1' => 'Vitosha Blvd 1',
            ...$this->shippingPayload(),
        ])->assertStatus(201)->assertJsonPath('order.total.minor', 99 * 1000);

        $this->assertSame(401, app(StockLevelRepository::class)->findByVariationId($variationId)->quantity(), '99 units left the stock, not 198');
    }
}
