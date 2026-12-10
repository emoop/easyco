<?php

namespace Tests\Feature\Security;

use App\Mail\MailTemplates;
use App\Mail\SendAccountMailJob;
use App\Services\GuestOrderAttacher;
use App\Settings\Contracts\SiteSettingsRepository;
use App\Settings\StoreLocale;
use DateTimeImmutable;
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
use EasyCo\Promotions\Contracts\PromotionRepository;
use EasyCo\Promotions\Enums\PromotionDiscountType;
use EasyCo\Promotions\Promotion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\Concerns\ProvidesCheckoutShipping;
use Tests\TestCase;

/**
 * SEC-4a (independent review findings 3, 5 and 6; the owner's decisions).
 *
 *  1. The «per customer» limit and the «new customers only» rule also hold for GUESTS: a customer is the account OR the normalised email OR the
 *     normalised phone (E.164), and earlier redemptions / orders matching ANY of them count.
 *  2. A guest order placed with the email of a VERIFIED account is not attached automatically: the owner gets one mail with a signed 7-day link and
 *     the order is attached only when the owner, logged in to that account, confirms.
 *  3. PUT /api/cart/promotion answers ONE neutral status and body for a code that does not exist and for one that cannot be used.
 */
final class PromoAndGuestAttachTest extends TestCase
{
    use RefreshDatabase;
    use ProvidesCheckoutShipping;

    private static int $counter = 0;

    private ?PriceList $priceList = null;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->withHeader('Referer', 'http://localhost/');
    }

    // ------------------------------------------------------------------ fixtures

    private function variation(int $stock = 20): string
    {
        $n = (string) ++self::$counter;
        $product = Product::createSimple("Sec4 Product {$n}", "SEC4-{$n}", "sec4-product-{$n}");
        $product->publish();
        app(ProductRepository::class)->save($product);
        $variationId = (string) $product->variations()[0]->id();

        if ($this->priceList === null) {
            $this->priceList = PriceList::createSystemList('Regular Prices', PriceListMode::FIXED_ITEMS, priority: 0);
            app(PriceListRepository::class)->save($this->priceList);
        }

        app(PriceListItemRepository::class)->save(new PriceListItem(null, $this->priceList->id(), PriceListItemTargetType::VARIATION, $variationId, Price::exclusiveOfTax(Money::fromDecimal('50.00', 'EUR'), 0)));
        app(StockLevelRepository::class)->save(StockLevel::forVariation($variationId, $stock));

        return $variationId;
    }

    private function promotion(string $code, ?int $perCustomer = null, bool $newCustomersOnly = false, ?DateTimeImmutable $validUntil = null, ?Money $minimumSpend = null, ?int $total = null): Promotion
    {
        $promotion = Promotion::create(
            code: $code,
            discountType: PromotionDiscountType::PERCENTAGE,
            percentageBasisPoints: 1000,
            minimumSpend: $minimumSpend,
            newCustomersOnly: $newCustomersOnly,
            usageLimitTotal: $total,
            usageLimitPerCustomer: $perCustomer,
            validUntil: $validUntil,
        );
        app(PromotionRepository::class)->save($promotion);

        return $promotion;
    }

    /** A new cart (a fresh guest session or the account's cart) with one line; returns its id. */
    private function cart(): string
    {
        return (string) $this->postJson('/api/cart/lines', ['variation_id' => $this->variation(), 'quantity' => 1])->assertStatus(201)->json('cart_id');
    }

    /** @return array<string, mixed> */
    private function payload(string $cartId, array $overrides = []): array
    {
        return array_merge([
            'cart_id' => $cartId,
            'email' => 'guest@example.com',
            'recipient_first_name' => 'Gina', 'recipient_last_name' => 'Guest',
            'phone' => '+359888111111',
            'payment_method' => 'cash_on_delivery',
            'delivery_type' => 'street_address',
            'country' => 'BG',
            'city' => 'Sofia',
            'postal_code' => '1000',
            'address_line_1' => 'Vitosha Blvd 1',
            ...$this->shippingPayload(),
        ], $overrides);
    }

    /** A guest checkout in a fresh session, with an optional code; returns the checkout response. */
    private function guestCheckout(array $overrides = [], ?string $code = null): \Illuminate\Testing\TestResponse
    {
        $this->flushSession();
        $cartId = $this->cart();

        if ($code !== null) {
            $this->putJson('/api/cart/promotion', ['code' => $code])->assertStatus(200);
        }

        return $this->postJson('/api/checkout', $this->payload($cartId, $overrides));
    }

    private function account(string $email, bool $verified = true): AccountModel
    {
        $account = Account::register($email, 'hashed-password');
        app(AccountRepository::class)->save($account);
        $model = AccountModel::findOrFail($account->id());

        if ($verified) {
            $model->forceFill(['email_verified_at' => now()])->save();
        }

        return $model->fresh();
    }

    private function locale(string $locale): void
    {
        app(SiteSettingsRepository::class)->set(StoreLocale::KEY, $locale);
    }

    /** @return array{0: string, 1: string, 2: string} [id, expires, signature] of the claim link mailed to $email */
    private function claimLink(string $email): array
    {
        $jobs = Queue::pushed(SendAccountMailJob::class, fn (SendAccountMailJob $job): bool => $job->templateKey === MailTemplates::ACCOUNT_ORDER_CLAIM && $job->email === $email);
        $this->assertCount(1, $jobs, 'exactly one claim mail');
        $url = $jobs->first()->links['action_link']['url'];
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame('/account/orders/claim', parse_url($url, PHP_URL_PATH));

        return [(string) $query['id'], (string) $query['expires'], (string) $query['signature']];
    }

    private function claimUrl(array $link): string
    {
        return '/account/orders/claim?'.http_build_query(['id' => $link[0], 'expires' => $link[1], 'signature' => $link[2]]);
    }

    // ------------------------------------------------------------------ STEP 1: the attacks

    public function test_a_guest_cannot_use_a_one_per_customer_code_twice_with_the_same_email(): void
    {
        $this->promotion('ONCE', perCustomer: 1);

        $this->guestCheckout([], 'ONCE')->assertStatus(201);
        $second = $this->guestCheckout(['phone' => '+359888222222'], 'ONCE');

        $second->assertStatus(422)->assertJsonPath('reason', 'promotion_no_longer_valid');
        $this->assertSame(1, OrderModel::count());
        $this->assertSame(1, DB::table('promotion_redemptions')->count());
    }

    public function test_a_guest_cannot_use_a_one_per_customer_code_twice_with_the_same_phone_and_another_email(): void
    {
        $this->promotion('ONCE', perCustomer: 1);

        $this->guestCheckout([], 'ONCE')->assertStatus(201);
        // the same number typed the national way: the checkout's own parser makes it the same E.164 key
        $second = $this->guestCheckout(['email' => 'other@example.com', 'phone' => '0888 111 111'], 'ONCE');

        $second->assertStatus(422)->assertJsonPath('reason', 'promotion_no_longer_valid');
        $this->assertSame(1, DB::table('promotion_redemptions')->count());
    }

    public function test_a_guest_order_with_the_email_of_a_verified_account_is_not_attached(): void
    {
        $owner = $this->account('owner@example.com');

        $response = $this->guestCheckout(['email' => 'Owner@Example.com ']);

        $response->assertStatus(201);
        $this->assertNull(OrderModel::query()->findOrFail($response->json('order.id'))->account_id);
    }

    public function test_an_unknown_code_and_an_expired_code_get_identical_answers(): void
    {
        $this->promotion('OLD', validUntil: new DateTimeImmutable('-1 day'));
        $this->cart();

        $unknown = $this->putJson('/api/cart/promotion', ['code' => 'NOPE']);
        $expired = $this->putJson('/api/cart/promotion', ['code' => 'OLD']);

        $this->assertSame($unknown->getStatusCode(), $expired->getStatusCode());
        $this->assertSame($unknown->getContent(), $expired->getContent());
        $this->assertSame(422, $expired->getStatusCode());
    }

    // ------------------------------------------------------------------ STEP 3: per customer, guests and accounts

    public function test_a_first_time_guest_gets_the_code(): void
    {
        $this->promotion('ONCE', perCustomer: 1);

        $first = $this->guestCheckout([], 'ONCE')->assertStatus(201);
        // another person (other email, other phone) is a new customer and gets it too
        $other = $this->guestCheckout(['email' => 'second@example.com', 'phone' => '+359888333333'], 'ONCE')->assertStatus(201);

        $this->assertSame(2, DB::table('promotion_redemptions')->count());
        $this->assertSame('once', OrderModel::query()->findOrFail($first->json('order.id'))->applied_promotion_code ?? '');
        $this->assertSame('once', OrderModel::query()->findOrFail($other->json('order.id'))->applied_promotion_code ?? '');
    }

    public function test_a_guest_whose_email_already_redeemed_as_an_account_is_refused(): void
    {
        $this->promotion('ONCE', perCustomer: 1);
        $account = $this->account('acc@example.com');

        $this->actingAs($account, 'customer');
        $this->postJson('/api/checkout', $this->payload($this->cartWithCode('ONCE'), ['email' => 'acc@example.com']))->assertStatus(201);
        $this->app['auth']->guard('customer')->logout();

        $this->guestCheckout(['email' => 'ACC@example.com', 'phone' => '+359888444444'], 'ONCE')
            ->assertStatus(422)->assertJsonPath('reason', 'promotion_no_longer_valid');
    }

    public function test_an_account_customer_is_unchanged(): void
    {
        $this->promotion('ONCE', perCustomer: 1);
        $account = $this->account('acc@example.com');
        $this->actingAs($account, 'customer');

        $this->postJson('/api/checkout', $this->payload($this->cartWithCode('ONCE'), ['email' => 'acc@example.com']))->assertStatus(201);
        // the same account with another email and phone on the order: still the same customer
        $this->postJson('/api/checkout', $this->payload($this->cartWithCode('ONCE', expectApplied: false), ['email' => 'elsewhere@example.com', 'phone' => '+359888555555']))
            ->assertStatus(422)->assertJsonPath('reason', 'promotion_no_longer_valid');

        $this->assertSame(1, DB::table('promotion_redemptions')->count());
        $this->assertSame((string) $account->getKey(), (string) DB::table('promotion_redemptions')->value('account_id'));
    }

    /** an account's cart with a line and (when it can still be applied) the code; returns the cart id */
    private function cartWithCode(string $code, bool $expectApplied = true): string
    {
        $cartId = $this->cart();
        $this->putJson('/api/cart/promotion', ['code' => $code])->assertStatus($expectApplied ? 200 : 422);

        if (! $expectApplied) {
            // the soft check already refuses it at the cart; store it directly to prove the checkout's own check
            DB::table('carts')->where('id', $cartId)->update(['applied_promotion_code' => $code]);
        }

        return $cartId;
    }

    public function test_the_locked_check_inside_the_transaction_counts_the_guest_identity_too(): void
    {
        $promotion = $this->promotion('ONCE', perCustomer: 1);
        $this->guestCheckout([], 'ONCE')->assertStatus(201);
        $orderId = (string) OrderModel::query()->value('id');

        // the same email (other case), another phone, no account: the locked re-check refuses before anything is written
        $refused = false;
        try {
            DB::transaction(fn () => app(\App\Services\PromotionRedeemer::class)->redeemAtomically(
                $promotion,
                $orderId,
                \App\Services\PromotionCustomer::of(null, 'GUEST@example.com', '+359888000000'),
                new DateTimeImmutable(),
            ));
        } catch (\App\Services\Exceptions\PromotionNoLongerValidException $e) {
            $refused = $e->getMessage() !== '';
        }

        $this->assertTrue($refused);
        $this->assertSame(1, DB::table('promotion_redemptions')->count());
    }

    // ------------------------------------------------------------------ STEP 3: «new customers only» by email / phone

    public function test_new_customers_only_a_new_guest_gets_it(): void
    {
        $this->promotion('NEW', newCustomersOnly: true);

        $this->guestCheckout([], 'NEW')->assertStatus(201);
        $this->assertSame(1, DB::table('promotion_redemptions')->count());
    }

    public function test_new_customers_only_a_guest_whose_email_has_orders_is_not_new(): void
    {
        $this->promotion('NEW', newCustomersOnly: true);
        $this->guestCheckout()->assertStatus(201);

        $this->guestCheckout(['phone' => '+359888777777'], 'NEW')
            ->assertStatus(422)->assertJsonPath('reason', 'promotion_no_longer_valid');
    }

    public function test_new_customers_only_a_guest_whose_phone_has_orders_is_not_new(): void
    {
        $this->promotion('NEW', newCustomersOnly: true);
        $this->guestCheckout()->assertStatus(201);

        $this->guestCheckout(['email' => 'fresh@example.com', 'phone' => '0888111111'], 'NEW')
            ->assertStatus(422)->assertJsonPath('reason', 'promotion_no_longer_valid');
    }

    public function test_new_customers_only_an_account_with_no_orders_gets_it_and_a_cancelled_order_does_not_count(): void
    {
        $this->promotion('NEW', newCustomersOnly: true);
        $previous = $this->guestCheckout(['email' => 'acc@example.com', 'phone' => '+359888999000'])->assertStatus(201);
        DB::table('orders')->where('id', $previous->json('order.id'))->update(['status' => 'cancelled']);

        $this->actingAs($this->account('acc@example.com'), 'customer');
        $this->postJson('/api/checkout', $this->payload($this->cartWithCode('NEW'), ['email' => 'acc@example.com', 'phone' => '+359888999000']))->assertStatus(201);
    }

    // ------------------------------------------------------------------ STEP 3: a guest order with a verified account's email

    public function test_the_owner_gets_one_claim_mail_and_the_order_stays_a_guest_order(): void
    {
        $owner = $this->account('owner@example.com');

        $order = $this->guestCheckout(['email' => 'owner@example.com'])->assertStatus(201);

        $this->claimLink('owner@example.com');
        $this->assertNull(OrderModel::query()->findOrFail($order->json('order.id'))->account_id);

        // it is not in the account
        $this->actingAs($owner, 'customer');
        $this->getJson('/api/account/orders')->assertOk()->assertJsonCount(0, 'data');

        // the bulk attach (command, verification, email change) leaves it alone too
        $this->assertSame(0, app(GuestOrderAttacher::class)->attach($owner));
        $this->assertNull(OrderModel::query()->findOrFail($order->json('order.id'))->account_id);
    }

    public function test_no_claim_mail_for_an_unverified_account_or_an_unknown_email(): void
    {
        $this->account('unverified@example.com', verified: false);

        $this->guestCheckout(['email' => 'unverified@example.com'])->assertStatus(201);
        $this->guestCheckout(['email' => 'nobody@example.com', 'phone' => '+359888121212'])->assertStatus(201);

        Queue::assertNotPushed(SendAccountMailJob::class, fn (SendAccountMailJob $job): bool => $job->templateKey === MailTemplates::ACCOUNT_ORDER_CLAIM);
        $this->assertSame(0, DB::table('order_attach_requests')->count());
    }

    public function test_the_checkout_answer_never_says_an_account_exists(): void
    {
        $this->account('owner@example.com');

        $withAccount = $this->guestCheckout(['email' => 'owner@example.com'])->assertStatus(201)->json();
        $without = $this->guestCheckout(['email' => 'nobody@example.com', 'phone' => '+359888121212'])->assertStatus(201)->json();

        $shape = static fn (array $body): array => array_map(static fn ($v) => is_array($v) ? array_keys($v) : gettype($v), $body);
        $this->assertSame($shape($without), $shape($withAccount));
        $this->assertStringNotContainsString('account', strtolower((string) json_encode(array_diff_key($withAccount, ['confirmation_url' => 1]))));
    }

    public function test_the_claim_link_attaches_only_for_the_logged_in_owner_and_only_once(): void
    {
        $owner = $this->account('owner@example.com');
        $stranger = $this->account('stranger@example.com');
        $orderId = (string) $this->guestCheckout(['email' => 'owner@example.com'])->assertStatus(201)->json('order.id');
        $link = $this->claimLink('owner@example.com');
        $this->flushSession();
        $this->app['auth']->guard('customer')->logout();

        // a guest is sent to the login, with this page as the way back
        $this->get($this->claimUrl($link))->assertRedirect('/account/login?redirect='.str_replace('%2F', '/', rawurlencode($this->claimUrl($link))));
        $this->post($this->claimUrl($link))->assertRedirect();
        $this->assertNull(OrderModel::query()->findOrFail($orderId)->account_id);

        // another account: the neutral invalid page, nothing attached
        $this->actingAs($stranger, 'customer');
        $this->get($this->claimUrl($link))->assertStatus(404);
        $this->post($this->claimUrl($link))->assertStatus(404);
        $this->assertNull(OrderModel::query()->findOrFail($orderId)->account_id);
        $this->app['auth']->guard('customer')->logout();

        // the owner: GET only asks, POST attaches
        $this->actingAs($owner, 'customer');
        $this->get($this->claimUrl($link))->assertOk()->assertSee(__('order_claim.title'));
        $this->assertNull(OrderModel::query()->findOrFail($orderId)->account_id);
        $this->post($this->claimUrl($link))->assertOk()->assertSee(__('order_claim.done_title'));
        $this->assertSame((string) $owner->getKey(), (string) OrderModel::query()->findOrFail($orderId)->account_id);
        $this->getJson('/api/account/orders')->assertOk()->assertJsonCount(1, 'data');

        // used: a second use is the invalid page and changes nothing
        $this->post($this->claimUrl($link))->assertStatus(404);
        $this->get($this->claimUrl($link))->assertStatus(404);
    }

    public function test_the_claim_link_expires_after_seven_days_and_a_tampered_link_is_refused(): void
    {
        $owner = $this->account('owner@example.com');
        $orderId = (string) $this->guestCheckout(['email' => 'owner@example.com'])->assertStatus(201)->json('order.id');
        $link = $this->claimLink('owner@example.com');
        $this->actingAs($owner, 'customer');

        $tampered = [$link[0], (string) ((int) $link[1] + 60), $link[2]];
        $this->post($this->claimUrl($tampered))->assertStatus(404);

        $this->travel(7 * 86400 + 60)->seconds();
        $this->get($this->claimUrl($link))->assertStatus(404);
        $this->post($this->claimUrl($link))->assertStatus(404);
        $this->assertNull(OrderModel::query()->findOrFail($orderId)->account_id);
    }

    public function test_a_pending_order_does_not_change_the_accounts_new_customer_status(): void
    {
        $owner = $this->account('owner@example.com');
        $this->promotion('NEW', newCustomersOnly: true);
        $this->guestCheckout(['email' => 'owner@example.com', 'phone' => '+359888131313'])->assertStatus(201);

        $this->actingAs($owner, 'customer');
        $this->postJson('/api/checkout', $this->payload($this->cartWithCode('NEW'), ['email' => 'owner@example.com', 'phone' => '+359888141414']))->assertStatus(201);
    }

    // ------------------------------------------------------------------ STEP 3: one neutral promo answer

    /** @return array<string, string> every refusal kind => its code */
    private function refusableCodes(): array
    {
        $this->promotion('OLD', validUntil: new DateTimeImmutable('-1 day'));
        $this->promotion('BIGSPEND', minimumSpend: Money::fromDecimal('1000.00', 'EUR'));
        $this->promotion('USEDUP', total: 1);
        $this->guestCheckout(['email' => 'first@example.com', 'phone' => '+359888151515'], 'USEDUP')->assertStatus(201);
        $this->flushSession();
        $inactive = $this->promotion('OFF');
        $inactive->deactivate();
        app(PromotionRepository::class)->save($inactive);

        return ['unknown' => 'NOPE-'.bin2hex(random_bytes(3)), 'expired' => 'OLD', 'minimum_spend' => 'BIGSPEND', 'used_up' => 'USEDUP', 'inactive' => 'OFF'];
    }

    public function test_every_refused_code_gets_the_same_answer_byte_for_byte_in_bg_and_en_and_nothing_is_stored(): void
    {
        $codes = $this->refusableCodes();
        $this->cart();

        foreach (['bg' => 'Кодът не е валиден.', 'en' => 'This code is not valid.'] as $locale => $text) {
            $this->locale($locale);
            // the promo limiter stays (10 a minute per IP); each locale's five tries start from a clear budget
            cache()->flush();
            $answers = [];

            foreach ($codes as $kind => $code) {
                $response = $this->putJson('/api/cart/promotion', ['code' => $code]);
                $answers[$kind] = $response->getStatusCode().' '.$response->getContent();
            }

            $this->assertCount(1, array_unique($answers), "one answer in {$locale}: ".json_encode($answers, JSON_UNESCAPED_UNICODE));
            [$status, $body] = explode(' ', reset($answers), 2);
            $this->assertSame('422', $status);
            $this->assertSame(['message' => $text], json_decode($body, true));
        }

        $this->getJson('/api/cart')->assertOk()->assertJsonPath('promotion', null);
    }

    public function test_a_refused_code_never_replaces_the_one_already_applied(): void
    {
        $this->promotion('GOOD');
        $this->cart();
        $this->putJson('/api/cart/promotion', ['code' => 'GOOD'])->assertOk()->assertJsonPath('promotion.valid', true)->assertJsonPath('promotion.reason', null);

        $this->putJson('/api/cart/promotion', ['code' => 'NOPE'])->assertStatus(422);

        $this->getJson('/api/cart')->assertOk()->assertJsonPath('promotion.code', 'good');
    }

    public function test_the_refusal_reason_is_logged_for_the_merchant_without_personal_data(): void
    {
        $codes = $this->refusableCodes();
        $this->cart();
        Log::spy();

        $this->putJson('/api/cart/promotion', ['code' => $codes['expired']])->assertStatus(422);
        $this->putJson('/api/cart/promotion', ['code' => $codes['unknown']])->assertStatus(422);

        Log::shouldHaveReceived('info')->with('promotion.code_refused', Mockery::on(fn (array $context): bool => $context['reason'] === 'expired' && $context['promotion_id'] !== null && ! array_key_exists('email', $context)))->once();
        Log::shouldHaveReceived('info')->with('promotion.code_refused', Mockery::on(fn (array $context): bool => $context['reason'] === 'not_found' && $context['promotion_id'] === null))->once();
    }
}
