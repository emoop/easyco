<?php

namespace Tests\Feature\Security;

use App\Http\ApiRateLimits;
use App\Http\Controllers\Api\CheckoutEmailCheckController;
use App\Mail\SendAccountMailJob;
use App\Services\GuestOrderAttacher;
use EasyCo\Account\Account;
use EasyCo\Account\Contracts\AccountRepository;
use EasyCo\Account\Contracts\PasswordHasher;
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
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Concerns\ProvidesCheckoutShipping;
use Tests\TestCase;

/**
 * SEC-4a.1 (owner decision 2, reworked).
 *
 *  A. At checkout a GUEST who types the email of an existing account is told so (POST /api/checkout/email-check → has_account) and may log in in place;
 *     the owner accepted the disclosure with strict limits: guests with a non-empty cart only, the IP-alone limiter (5 a minute) and an hourly ceiling
 *     (30 an hour per IP), a Timebox, the email never logged.
 *  B. A guest order placed with the email of a VERIFIED account is neither mailed about nor attached: the owner, logged in, sees it in a band on /account
 *     and /account/orders and either adds it («Добави към профила»: once, own pending row, still a guest order with the account's email) or hides it for
 *     good («Не е моя»: it stays a guest order).
 */
final class GuestOrderBandAndEmailCheckTest extends TestCase
{
    use RefreshDatabase;
    use ProvidesCheckoutShipping;

    private const PASSWORD = 'a-good-long-password-42';

    private static int $counter = 0;

    private ?PriceList $priceList = null;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->withHeader('Referer', 'http://localhost/');
        // a short Timebox keeps the suite quick; the test of the timing sets its own
        config(['auth.account_timebox_duration' => 1_000]);
    }

    // ------------------------------------------------------------------ fixtures

    private function variation(): string
    {
        $n = (string) ++self::$counter;
        $product = Product::createSimple("Band Product {$n}", "BAND-{$n}", "band-product-{$n}", createdAt: now()->toDateTimeImmutable());
        $product->publish();
        app(ProductRepository::class)->save($product);
        $variationId = (string) $product->variations()[0]->id();

        if ($this->priceList === null) {
            $this->priceList = PriceList::createSystemList('Regular Prices', PriceListMode::FIXED_ITEMS, priority: 0);
            app(PriceListRepository::class)->save($this->priceList);
        }

        app(PriceListItemRepository::class)->save(new PriceListItem(null, $this->priceList->id(), PriceListItemTargetType::VARIATION, $variationId, Price::exclusiveOfTax(Money::fromDecimal('42.50', 'EUR'), 0)));
        app(StockLevelRepository::class)->save(StockLevel::forVariation($variationId, 20));

        return $variationId;
    }

    private function cart(): string
    {
        return (string) $this->postJson('/api/cart/lines', ['variation_id' => $this->variation(), 'quantity' => 1])->assertStatus(201)->json('cart_id');
    }

    /** A guest checkout in a fresh session; returns the order id. */
    private function guestOrder(string $email, string $phone = '+359888111111'): string
    {
        $this->app['auth']->guard('customer')->logout();
        $this->flushSession();
        $cartId = $this->cart();

        return (string) $this->postJson('/api/checkout', [
            'cart_id' => $cartId,
            'email' => $email,
            'recipient_first_name' => 'Gina', 'recipient_last_name' => 'Guest',
            'phone' => $phone,
            'payment_method' => 'cash_on_delivery',
            'delivery_type' => 'street_address',
            'country' => 'BG', 'city' => 'Sofia', 'postal_code' => '1000', 'address_line_1' => 'Vitosha Blvd 1',
            ...$this->shippingPayload(),
        ])->assertStatus(201)->json('order.id');
    }

    private function account(string $email, bool $verified = true): AccountModel
    {
        $account = Account::register(\EasyCo\Values\EmailAddress::from($email), app(PasswordHasher::class)->hash(self::PASSWORD));
        app(AccountRepository::class)->save($account);
        $model = AccountModel::findOrFail($account->id());

        if ($verified) {
            $model->forceFill(['email_verified_at' => now()])->save();
        }

        return $model->fresh();
    }

    private function check(string $email): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/checkout/email-check', ['email' => $email]);
    }

    private function accountOf(string $orderId): ?string
    {
        $value = OrderModel::query()->findOrFail($orderId)->account_id;

        return $value === null ? null : (string) $value;
    }

    private function rowStatus(string $orderId): ?string
    {
        return DB::table('order_attach_requests')->where('order_id', $orderId)->value('status');
    }

    // ------------------------------------------------------------------ A. the email check

    public function test_the_prompt_answer_is_true_only_for_a_verified_accounts_email_normalised_like_identity_keys(): void
    {
        $this->account('owner@example.com');
        $this->account('unverified@example.com', verified: false);
        $this->cart();

        $this->check('owner@example.com')->assertOk()->assertExactJson(['has_account' => true]);
        $this->check('  Owner@Example.COM ')->assertOk()->assertExactJson(['has_account' => true]);
        $this->check('nobody@example.com')->assertOk()->assertExactJson(['has_account' => false]);
        $this->check('unverified@example.com')->assertOk()->assertExactJson(['has_account' => false]);
    }

    public function test_never_for_a_logged_in_customer_a_visitor_without_a_cart_or_a_request_without_a_session(): void
    {
        $owner = $this->account('owner@example.com');

        // no cart yet
        $this->check('owner@example.com')->assertStatus(403)->assertJsonMissingPath('has_account');

        // an empty cart (the only line removed) is no cart either
        $variation = $this->variation();
        $this->postJson('/api/cart/lines', ['variation_id' => $variation, 'quantity' => 1])->assertStatus(201);
        $this->deleteJson('/api/cart/lines/'.$variation)->assertSuccessful();
        $this->check('owner@example.com')->assertStatus(403)->assertJsonMissingPath('has_account');

        // a signed-in customer
        $this->actingAs($owner, 'customer');
        $this->cart();
        $this->check('owner@example.com')->assertStatus(403)->assertJsonMissingPath('has_account');
        $this->app['auth']->guard('customer')->logout();

        // no session (no frontend Referer): the short 419 of session.required, never a 500
        $this->flushHeaders();
        $this->check('owner@example.com')->assertStatus(419)->assertJsonMissingPath('has_account');
    }

    public function test_the_answer_shape_and_time_do_not_depend_on_the_email_beyond_has_account(): void
    {
        $this->account('owner@example.com');
        $this->cart();
        config(['auth.account_timebox_duration' => 150_000]);

        $answers = [];
        foreach (['owner@example.com', 'nobody@example.com', 'x'] as $email) {
            $started = microtime(true);
            $response = $this->check($email)->assertOk();
            $answers[$email] = ['ms' => (microtime(true) - $started) * 1000, 'keys' => array_keys($response->json()), 'type' => $response->headers->get('Content-Type')];
        }

        foreach ($answers as $email => $answer) {
            $this->assertSame(['has_account'], $answer['keys'], "one key for {$email}");
            // the Timebox holds every answer for at least its duration (Windows' sleep may wake a few milliseconds early: 10% for the scheduler)
            $this->assertGreaterThanOrEqual(135, $answer['ms'], "the Timebox holds the answer for {$email}");
        }

        $this->assertCount(1, array_unique(array_column($answers, 'type')));
    }

    public function test_the_limiter_bites_per_ip_and_a_new_session_does_not_reset_it(): void
    {
        $this->cart();

        for ($i = 1; $i <= 5; $i++) {
            $this->check("person{$i}@example.com")->assertOk();
        }

        $this->check('person6@example.com')->assertStatus(429)->assertJsonPath('reason', 'too_many_requests');

        // a fresh session (a new cart, a new cookie) buys nothing
        $this->flushSession();
        $this->cart();
        $this->check('person7@example.com')->assertStatus(429);

        // another IP has its own minute
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);
        $this->flushSession();
        $this->cart();
        $this->check('person8@example.com')->assertOk();
    }

    public function test_the_hourly_ceiling_of_30_per_ip_bites_too(): void
    {
        $this->cart();

        for ($i = 0; $i < CheckoutEmailCheckController::HOURLY_LIMIT; $i++) {
            RateLimiter::hit(ApiRateLimits::CHECKOUT_EMAIL_CHECK.'-hour|127.0.0.1', 3600);
        }

        $this->check('someone@example.com')->assertStatus(429)->assertJsonPath('reason', 'too_many_requests')->assertJsonMissingPath('has_account');
    }

    public function test_the_email_is_never_logged(): void
    {
        $this->account('owner@example.com');
        $this->cart();
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event->message.' '.json_encode($event->context);
        });

        $this->check('owner@example.com')->assertOk();
        $this->check('secret-person@example.com')->assertOk();
        for ($i = 0; $i < 5; $i++) {
            $this->check('secret-person@example.com');
        }

        foreach ($logged as $line) {
            $this->assertStringNotContainsString('owner@example.com', $line);
            $this->assertStringNotContainsString('secret-person', $line);
        }
    }

    public function test_login_from_the_prompt_keeps_the_cart(): void
    {
        $this->account('owner@example.com');
        $variation = $this->variation();
        $this->postJson('/api/cart/lines', ['variation_id' => $variation, 'quantity' => 2])->assertStatus(201);
        $this->check('owner@example.com')->assertOk()->assertExactJson(['has_account' => true]);

        $this->postJson('/api/account/login', ['email' => 'owner@example.com', 'password' => self::PASSWORD])->assertOk();

        $cart = $this->getJson('/api/cart')->assertOk();
        $this->assertSame([$variation => 2], collect($cart->json('lines'))->mapWithKeys(fn (array $line) => [$line['variation_id'] => $line['quantity']])->all());
        // and a signed-in customer no longer asks
        $this->check('owner@example.com')->assertStatus(403);
    }

    // ------------------------------------------------------------------ B. the band in the account

    public function test_no_mail_and_no_attach_at_placement_one_pending_row_for_a_verified_account_only(): void
    {
        $owner = $this->account('owner@example.com');
        $this->account('unverified@example.com', verified: false);

        $mine = $this->guestOrder('owner@example.com');
        $unverified = $this->guestOrder('unverified@example.com', '+359888222222');

        Queue::assertNotPushed(SendAccountMailJob::class);
        $this->assertNull($this->accountOf($mine));
        $this->assertSame(GuestOrderAttacher::PENDING, $this->rowStatus($mine));
        $this->assertNull($this->rowStatus($unverified));
        $this->assertSame((string) $owner->getKey(), (string) DB::table('order_attach_requests')->where('order_id', $mine)->value('account_id'));
    }

    public function test_the_band_lists_only_this_accounts_matching_guest_orders_with_number_date_and_total(): void
    {
        $owner = $this->account('owner@example.com');
        $this->account('other@example.com');
        $first = $this->guestOrder('owner@example.com');
        $second = $this->guestOrder('OWNER@example.com', '+359888333333');
        $others = $this->guestOrder('other@example.com', '+359888444444');
        $unrelated = $this->guestOrder('nobody@example.com', '+359888555555');

        $this->actingAs($owner, 'customer');

        foreach (['/account', '/account/orders'] as $page) {
            $html = $this->get($page)->assertOk()->getContent();

            $this->assertStringContainsString(trans_choice('account_pages.guest_orders_title', 2, ['count' => 2]), $html, $page);
            $this->assertStringContainsString('data-sf-guest-order="'.$first.'"', $html);
            $this->assertStringContainsString('data-sf-guest-order="'.$second.'"', $html);
            $this->assertStringNotContainsString('data-sf-guest-order="'.$others.'"', $html);
            $this->assertStringNotContainsString('data-sf-guest-order="'.$unrelated.'"', $html);
            // the total, never the personal data of the order
            $this->assertMatchesRegularExpression('/sf-acc-guest-total">[^<]*\d/u', $html);
            $this->assertStringNotContainsString('Vitosha', $html);
            $this->assertStringNotContainsString('+359888', $html);
        }

        // one order: the singular sentence
        DB::table('order_attach_requests')->where('order_id', $second)->update(['status' => GuestOrderAttacher::DISMISSED]);
        $this->get('/account')->assertOk()->assertSee(trans_choice('account_pages.guest_orders_title', 1, ['count' => 1]));
        $this->assertNotSame(trans_choice('account_pages.guest_orders_title', 1, ['count' => 1]), trans_choice('account_pages.guest_orders_title', 2, ['count' => 2]));
    }

    public function test_the_band_texts_are_bg_and_en_with_singular_and_plural(): void
    {
        $this->assertSame('Има 1 поръчка с вашия имейл, направена без вход.', trans_choice('account_pages.guest_orders_title', 1, ['count' => 1], 'bg'));
        $this->assertSame('Има 3 поръчки с вашия имейл, направени без вход.', trans_choice('account_pages.guest_orders_title', 3, ['count' => 3], 'bg'));
        $this->assertSame('There is 1 order with your email placed without logging in.', trans_choice('account_pages.guest_orders_title', 1, ['count' => 1], 'en'));
        $this->assertSame('There are 3 orders with your email placed without logging in.', trans_choice('account_pages.guest_orders_title', 3, ['count' => 3], 'en'));
        $this->assertSame('Добави към профила', __('account_pages.guest_orders_add', [], 'bg'));
        $this->assertSame('Не е моя', __('account_pages.guest_orders_dismiss', [], 'bg'));
        $this->assertSame('Имате профил с този имейл. Влезте, за да виждате поръчката в профила си.', __('storefront.checkout_account.prompt', [], 'bg'));
        $this->assertSame('Продължи като гост', __('storefront.checkout_account.prompt_guest', [], 'bg'));
    }

    public function test_add_attaches_once_only_for_the_logged_in_owner(): void
    {
        $owner = $this->account('owner@example.com');
        $stranger = $this->account('stranger@example.com');
        $order = $this->guestOrder('owner@example.com');

        // a guest: to the login, nothing written
        $this->post('/account/orders/guest/'.$order.'/add')->assertRedirect();
        $this->assertNull($this->accountOf($order));

        // another account: refused
        $this->actingAs($stranger, 'customer');
        $this->post('/account/orders/guest/'.$order.'/add')->assertRedirect('/account?notice=guest-order-refused');
        $this->assertNull($this->accountOf($order));
        $this->app['auth']->guard('customer')->logout();

        // the owner: attached, back to the page the band was on
        $this->actingAs($owner, 'customer');
        $this->post('/account/orders/guest/'.$order.'/add', ['back' => 'orders'])->assertRedirect('/account/orders?notice=guest-order-added');
        $this->assertSame((string) $owner->getKey(), $this->accountOf($order));
        $this->assertSame(GuestOrderAttacher::ADDED, $this->rowStatus($order));
        $this->getJson('/api/account/orders')->assertOk()->assertJsonCount(1, 'data');
        $this->get('/account')->assertOk()->assertDontSee('data-sf-guest-order="'.$order.'"', false);

        // once: a second press changes nothing
        $this->post('/account/orders/guest/'.$order.'/add')->assertRedirect('/account?notice=guest-order-refused');
        $this->assertSame(GuestOrderAttacher::ADDED, $this->rowStatus($order));
    }

    public function test_add_is_refused_for_an_order_already_attached_or_an_email_that_no_longer_matches(): void
    {
        $owner = $this->account('owner@example.com');
        $attached = $this->guestOrder('owner@example.com');
        $changed = $this->guestOrder('owner@example.com', '+359888666666');
        $other = $this->account('other@example.com');

        // attached meanwhile (to another account, by any path): refused, never moved
        DB::table('orders')->where('id', $attached)->update(['account_id' => $other->getKey()]);
        // the account's email changed since: the order's email is not the owner's any more
        $this->actingAs($owner, 'customer');
        $owner->forceFill(['email' => 'renamed@example.com'])->save();

        $this->post('/account/orders/guest/'.$attached.'/add')->assertRedirect('/account?notice=guest-order-refused');
        $this->post('/account/orders/guest/'.$changed.'/add')->assertRedirect('/account?notice=guest-order-refused');

        $this->assertSame((string) $other->getKey(), $this->accountOf($attached));
        $this->assertNull($this->accountOf($changed));
        $this->assertSame(GuestOrderAttacher::PENDING, $this->rowStatus($changed));
    }

    public function test_not_mine_hides_for_good_and_the_order_stays_a_guest_order(): void
    {
        $owner = $this->account('owner@example.com');
        $order = $this->guestOrder('owner@example.com');
        $this->actingAs($owner, 'customer');

        $this->post('/account/orders/guest/'.$order.'/dismiss', ['back' => 'orders'])->assertRedirect('/account/orders?notice=guest-order-dismissed');

        $this->assertSame(GuestOrderAttacher::DISMISSED, $this->rowStatus($order));
        $this->assertNull($this->accountOf($order));
        $this->get('/account')->assertOk()->assertDontSee('data-sf-guest-order="'.$order.'"', false);
        $this->get('/account/orders')->assertOk()->assertDontSee('data-sf-guest-order="'.$order.'"', false);

        // for good: neither «Добави» nor the bulk attach brings it back
        $this->post('/account/orders/guest/'.$order.'/add')->assertRedirect('/account?notice=guest-order-refused');
        $this->assertSame(0, app(GuestOrderAttacher::class)->attach($owner->fresh()));
        $this->assertNull($this->accountOf($order));
    }

    public function test_the_bulk_attach_skips_orders_with_a_row(): void
    {
        $owner = $this->account('owner@example.com');
        $pending = $this->guestOrder('owner@example.com');
        // an older guest order of the address with NO row (placed before the account was verified) is still the bulk attach's
        DB::table('order_attach_requests')->where('order_id', $pending)->delete();
        $older = $pending;
        $pending = $this->guestOrder('owner@example.com', '+359888777777');

        $this->assertSame(1, app(GuestOrderAttacher::class)->attach($owner));
        $this->assertSame((string) $owner->getKey(), $this->accountOf($older));
        $this->assertNull($this->accountOf($pending));
    }

    public function test_the_new_customer_status_is_unchanged_while_pending_or_dismissed_and_changes_once_added(): void
    {
        $owner = $this->account('owner@example.com');
        app(PromotionRepository::class)->save(Promotion::create(code: 'NEW', discountType: PromotionDiscountType::PERCENTAGE, percentageBasisPoints: 1000, newCustomersOnly: true));
        $order = $this->guestOrder('owner@example.com');

        $this->actingAs($owner, 'customer');
        $this->cart();
        $this->putJson('/api/cart/promotion', ['code' => 'NEW'])->assertOk()->assertJsonPath('promotion.valid', true);

        $this->post('/account/orders/guest/'.$order.'/dismiss');
        $this->getJson('/api/cart')->assertOk()->assertJsonPath('promotion.valid', true);

        // added: the order is the account's, so the account is no longer new
        DB::table('order_attach_requests')->where('order_id', $order)->update(['status' => GuestOrderAttacher::PENDING]);
        $this->post('/account/orders/guest/'.$order.'/add')->assertRedirect('/account?notice=guest-order-added');
        $this->getJson('/api/cart')->assertOk()->assertJsonPath('promotion.valid', false);
    }
}
