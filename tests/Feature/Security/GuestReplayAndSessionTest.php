<?php

namespace Tests\Feature\Security;

use App\Http\Middleware\PersistGuestCartToken;
use App\Settings\Contracts\SiteSettingsRepository;
use App\Settings\StoreLocale;
use EasyCo\Account\Account;
use EasyCo\Account\Contracts\AccountRepository;
use EasyCo\Account\Persistence\Eloquent\AccountModel;
use EasyCo\Catalog\Contracts\ProductRepository;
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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ProvidesCheckoutShipping;
use Tests\TestCase;

/**
 * SEC-3 (independent review findings 4 and 7, CART-fix-1).
 *
 *  - A guest's placed order cannot be read again from the same browser: after a successful order the guest's cart
 *    identity is rotated (session token forgotten, `easyco_cart` cookie cleared), and a replay of the checkout is answered
 *    as already placed ONLY within 15 minutes and only from the session that placed it, with the order number and the
 *    confirmation url alone (never name, phone, email, address, note or lines).
 *  - The public API never answers 500 for a request without a session (no frontend Origin/Referer, e.g. curl).
 */
final class GuestReplayAndSessionTest extends TestCase
{
    use RefreshDatabase;
    use ProvidesCheckoutShipping;

    private static int $counter = 0;

    private ?PriceList $priceList = null;

    /** The personal fields a replay must never carry. */
    private const PERSONAL = ['email', 'recipient_first_name', 'recipient_last_name', 'phone', 'country', 'city', 'postal_code', 'address_line_1', 'address_line_2', 'customer_note', 'lines', 'pickup_point_address', 'settlement', 'region'];

    private function stateful(): void
    {
        $this->withHeader('Referer', 'http://localhost/');
    }

    private function variation(int $stock = 10): string
    {
        $n = (string) ++self::$counter;
        $product = Product::createSimple("Sec3 Product {$n}", "SEC3-{$n}", "sec3-product-{$n}", createdAt: now()->toDateTimeImmutable());
        $product->publish();
        app(ProductRepository::class)->save($product);
        $variationId = (string) $product->variations()[0]->id();

        if ($this->priceList === null) {
            $this->priceList = PriceList::createSystemList('Regular Prices', PriceListMode::FIXED_ITEMS, priority: 0);
            app(PriceListRepository::class)->save($this->priceList);
        }

        app(PriceListItemRepository::class)->save(new PriceListItem(null, $this->priceList->id(), PriceListItemTargetType::VARIATION, $variationId, Price::exclusiveOfTax(Money::fromDecimal('10.00', 'EUR'), 0)));
        app(StockLevelRepository::class)->save(StockLevel::forVariation($variationId, $stock));

        return $variationId;
    }

    private function addLine(string $variationId, int $quantity = 1): string
    {
        return (string) $this->postJson('/api/cart/lines', ['variation_id' => $variationId, 'quantity' => $quantity])->assertStatus(201)->json('cart_id');
    }

    /** @return array<string, mixed> */
    private function payload(string $cartId, array $overrides = []): array
    {
        return array_merge([
            'cart_id' => $cartId,
            'email' => 'buyer-a@example.com',
            'recipient_first_name' => 'Anna', 'recipient_last_name' => 'Buyer',
            'phone' => '+359888111111',
            'payment_method' => 'cash_on_delivery',
            'delivery_type' => 'street_address',
            'country' => 'BG',
            'city' => 'Sofia',
            'postal_code' => '1000',
            'address_line_1' => 'Vitosha Blvd 1',
            'customer_note' => 'Ring twice',
            ...$this->shippingPayload(),
        ], $overrides);
    }

    /** The «someone else at the same browser» payload: dummy personal details. */
    private function intruder(string $cartId): array
    {
        return $this->payload($cartId, ['email' => 'intruder@example.com', 'recipient_first_name' => 'X', 'recipient_last_name' => 'Y', 'phone' => '+359888999999', 'customer_note' => null]);
    }

    /** Guest A buys; returns [cart id, the token A's cart had, the 201 body]. */
    private function guestOrder(): array
    {
        $this->stateful();
        $cartId = $this->addLine($this->variation());
        $token = (string) session('cart_token');
        $body = $this->postJson('/api/checkout', $this->payload($cartId))->assertStatus(201)->json();

        return [$cartId, $token, $body];
    }

    private function assertNoPersonalData(array $body): void
    {
        foreach (self::PERSONAL as $field) {
            $this->assertArrayNotHasKey($field, $body['order'] ?? [], "the replay must not carry order.{$field}");
        }

        $json = json_encode($body);
        foreach (['buyer-a@example.com', '+359888111111', 'Anna', 'Vitosha', 'Ring twice'] as $secret) {
            $this->assertStringNotContainsString($secret, $json, "the replay must not leak «{$secret}»");
        }
    }

    // ------------------------------------------------------------------ STEP 1: the attacks

    public function test_a_second_checkout_naming_a_placed_cart_does_not_return_the_earlier_buyers_details(): void
    {
        [$cartId] = $this->guestOrder();

        $replay = $this->postJson('/api/checkout', $this->intruder($cartId));

        $this->assertNotSame('buyer-a@example.com', $replay->json('order.email'), 'A\'s email is not returned');
        $this->assertNotSame('+359888111111', $replay->json('order.phone'), 'A\'s phone is not returned');
        $this->assertNoPersonalData($replay->json() ?? []);
        $this->assertSame(1, OrderModel::count());
    }

    public function test_after_a_guest_order_the_next_cart_in_the_same_browser_gets_a_new_token(): void
    {
        [$cartId, $token] = $this->guestOrder();

        $this->assertNull(session('cart_token'), 'the session forgot the bought cart\'s token');

        $nextCartId = $this->addLine($this->variation());

        $this->assertNotSame($cartId, $nextCartId);
        $this->assertNotNull(session('cart_token'));
        $this->assertNotSame($token, session('cart_token'), 'the next guest cart has a NEW token');
    }

    public function test_the_public_api_without_a_session_never_answers_500(): void
    {
        // No Origin / Referer: Sanctum's stateful pipeline does not run, so the request has no session (curl).
        $variationId = $this->variation();

        $this->getJson('/api/cart')->assertStatus(200)->assertJsonPath('cart_id', null)->assertJsonPath('lines', []);
        $this->postJson('/api/cart/lines', ['variation_id' => $variationId, 'quantity' => 1])->assertStatus(419)->assertExactJson(['message' => __('api.session_required')]);
        $this->postJson('/api/shipping/quote', ['delivery_type' => 'street_address', 'country' => 'BG', 'settlement' => 'Sofia'])->assertStatus(419)->assertExactJson(['message' => __('api.session_required')]);
        $this->postJson('/api/checkout', $this->payload('1'))->assertStatus(419)->assertExactJson(['message' => __('api.session_required')]);
    }

    // ------------------------------------------------------------------ STEP 3: the rest

    public function test_the_checkout_clears_the_guest_cart_cookie(): void
    {
        $this->stateful();
        $cartId = $this->addLine($this->variation());
        $token = (string) session('cart_token');

        // JSON requests send cookies only with credentials on; the process-wide cookie queue is emptied so this response carries only its own.
        $this->app['cookie']->flushQueuedCookies();
        $response = $this->withCredentials()->withCookie(PersistGuestCartToken::COOKIE, $token)->withUnencryptedCookie(PersistGuestCartToken::MARKER, '1')
            ->postJson('/api/checkout', $this->payload($cartId))->assertStatus(201);

        $response->assertCookieExpired(PersistGuestCartToken::COOKIE);
        $response->assertCookieExpired(PersistGuestCartToken::MARKER);
    }

    public function test_an_immediate_double_click_still_lands_on_the_confirmation_page_with_no_personal_data(): void
    {
        [$cartId, , $first] = $this->guestOrder();

        $replay = $this->postJson('/api/checkout', $this->payload($cartId))->assertStatus(201);

        $replay->assertJsonPath('already_placed', true);
        $this->assertSame($first['order']['id'], $replay->json('order.id'), 'the order number');
        $this->assertNotEmpty($replay->json('confirmation_url'));
        $this->assertSame(['already_placed', 'confirmation_url', 'order'], collect($replay->json())->keys()->sort()->values()->all());
        $this->assertSame(['id'], array_keys($replay->json('order')));
        $this->assertNoPersonalData($replay->json());
        $this->assertSame(1, OrderModel::count());
    }

    public function test_the_first_answer_is_unchanged_it_still_carries_the_order(): void
    {
        [, , $first] = $this->guestOrder();

        $this->assertFalse($first['already_placed']);
        $this->assertSame('buyer-a@example.com', $first['order']['email'], 'the customer who just placed the order sees it');
        $this->assertNotEmpty($first['order']['lines']);
    }

    public function test_a_replay_after_15_minutes_is_answered_like_an_unknown_cart(): void
    {
        [$cartId] = $this->guestOrder();
        $unknown = $this->postJson('/api/checkout', $this->payload('999999'))->assertStatus(404)->json();

        $this->travel(16)->minutes();

        $late = $this->postJson('/api/checkout', $this->payload($cartId))->assertStatus(404);
        $this->assertSame($unknown, $late->json(), 'no hint that an order exists');
        $this->assertSame(1, OrderModel::count());
    }

    public function test_the_server_side_window_refuses_a_late_replay_even_with_the_old_token(): void
    {
        // A session that still holds the bought cart's token (e.g. a concurrent request wrote it back), 20 minutes after placement:
        // the orchestrator's own window answers it like an unknown cart.
        [$cartId, $token] = $this->guestOrder();
        $unknown = $this->postJson('/api/checkout', $this->payload('999999'))->assertStatus(404)->json();
        OrderModel::query()->update(['placed_at' => now()->subMinutes(20)]);
        $this->flushSession();
        $this->withSession(['cart_token' => $token]);

        $late = $this->postJson('/api/checkout', $this->intruder($cartId))->assertStatus(404);
        $this->assertSame($unknown, $late->json());
    }

    public function test_a_replay_from_another_session_is_answered_like_an_unknown_cart(): void
    {
        [$cartId] = $this->guestOrder();
        $unknown = $this->postJson('/api/checkout', $this->payload('999999'))->assertStatus(404)->json();

        // Another browser: a fresh session (no token, no record of the placed cart).
        $this->flushSession();

        $other = $this->postJson('/api/checkout', $this->intruder($cartId))->assertStatus(404);
        $this->assertSame($unknown, $other->json());
    }

    public function test_a_logged_in_customer_is_unchanged(): void
    {
        $this->stateful();
        $account = Account::register(\EasyCo\Values\EmailAddress::from('sec3@example.com'), 'hashed-password');
        app(AccountRepository::class)->save($account);
        $this->actingAs(AccountModel::findOrFail($account->id()), 'customer');

        $cartId = $this->addLine($this->variation());
        $first = $this->postJson('/api/checkout', $this->payload($cartId))->assertStatus(201);
        $this->assertSame('sec3@example.com', $first->json('order.email'));

        $replay = $this->postJson('/api/checkout', $this->payload($cartId))->assertStatus(201)->assertJsonPath('already_placed', true);
        $this->assertSame($first->json('order.id'), $replay->json('order.id'));

        $nextCartId = $this->addLine($this->variation());
        $this->assertNotSame($cartId, $nextCartId);
        $this->assertSame(2, collect([$cartId, $nextCartId])->unique()->count());
    }

    public function test_the_other_public_routes_without_a_session_never_answer_500(): void
    {
        $variationId = $this->variation();

        foreach ([
            ['PATCH', '/api/cart/lines/'.$variationId, ['quantity' => 2]],
            ['DELETE', '/api/cart/lines/'.$variationId, []],
            ['PUT', '/api/cart/promotion', ['code' => 'X']],
            ['DELETE', '/api/cart/promotion', []],
            ['POST', '/api/account/login', ['email' => 'a@example.com', 'password' => 'secret-secret']],
            ['POST', '/api/account/register', ['email' => 'a@example.com', 'password' => 'secret-secret-1', 'password_confirmation' => 'secret-secret-1']],
        ] as [$method, $uri, $data]) {
            $status = $this->json($method, $uri, $data)->status();
            $this->assertLessThan(500, $status, "{$method} {$uri} answered {$status}");
        }

        foreach (['/api/account/me', '/api/account/orders', '/api/addresses'] as $uri) {
            $this->getJson($uri)->assertStatus(401)->assertExactJson(['message' => 'Unauthenticated.']);
        }

        $this->postJson('/api/account/logout')->assertStatus(401)->assertExactJson(['message' => 'Unauthenticated.']);
    }

    public function test_the_texts_are_translated_bg_and_en_and_unknown_equals_unsellable(): void
    {
        $this->assertSame('This item is not available.', trans('api.item_not_available', [], 'en'));
        $this->assertSame('Този продукт не е наличен.', trans('api.item_not_available', [], 'bg'));
        $this->assertNotSame('api.session_required', trans('api.session_required', [], 'en'));
        $this->assertNotSame('api.session_required', trans('api.session_required', [], 'bg'));
        $this->assertNotSame(trans('api.session_required', [], 'en'), trans('api.session_required', [], 'bg'));

        foreach (['bg', 'en'] as $locale) {
            app(SiteSettingsRepository::class)->set(StoreLocale::KEY, $locale);
            $this->stateful();
            $draft = Product::createSimple("Draft {$locale}", "SEC3-D-{$locale}", "sec3-draft-{$locale}", createdAt: now()->toDateTimeImmutable());
            app(ProductRepository::class)->save($draft);

            $unknown = $this->postJson('/api/cart/lines', ['variation_id' => '99999999', 'quantity' => 1])->assertStatus(422)->json();
            $unsellable = $this->postJson('/api/cart/lines', ['variation_id' => (string) $draft->variations()[0]->id(), 'quantity' => 1])->assertStatus(422)->json();

            $this->assertSame(['message' => trans('api.item_not_available', [], $locale)], $unknown);
            $this->assertSame($unknown, $unsellable);

            $this->flushHeaders();
            $this->postJson('/api/cart/lines', ['variation_id' => '1', 'quantity' => 1])->assertStatus(419)->assertExactJson(['message' => trans('api.session_required', [], $locale)]);
        }
    }
}
