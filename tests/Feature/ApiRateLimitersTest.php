<?php

namespace Tests\Feature;

use App\Http\ApiRateLimits;
use App\Settings\Contracts\SiteSettingsRepository;
use Illuminate\Cache\RateLimiter as LimiterRegistry;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use Tests\TestCase;

/**
 * Input-hardening pass 3, item (c): the named API rate limiters.
 *
 * ShippingQuoteEndpointTest already tests shipping-quote where it lives — its budget
 * against two SUCCESSFUL requests, its Bulgarian sentence, the fact that its budget is
 * per cart. What this file tests is the REGISTRY the pass turned ApiRateLimits into:
 * that the six limiters are exactly the six the class names, that each has one
 * config row and only the routes that document it, that a budget is spent the same way
 * at every one of them (the last request inside it is answered, the next one is a 429
 * in the STORE locale with the standard headers), and that the two key shapes the
 * class documents — the IP alone (four of the six), and the IP plus the identity of
 * the cart (shipping-quote and cart-write, whose work is per cart) — behave the way its docblock says
 * they do.
 *
 * WHY A BUDGET IS SPENT HERE WITH REQUESTS THE ENDPOINT REFUSES (a validation error,
 * no cart to promote): a limiter counts a request the moment it arrives, whatever the
 * endpoint then answers with, and a happy path in this file would mean building a
 * product, a price, a stock level and a cart before the third request could be shown
 * as refused — which would hide the limiter behind the setup. The one thing that
 * choice does NOT prove is that a successful request is counted;
 * ShippingQuoteEndpointTest's own 429 test (two 200s, then a 429) is that proof, on
 * the same middleware and the same hit() call.
 */
class ApiRateLimitersTest extends TestCase
{
    use RefreshDatabase;

    /** Two client IPs, so "another visitor" means something. */
    private const THIS_IP = '203.0.113.10';

    private const OTHER_IP = '203.0.113.11';

    /** The two key shapes ApiRateLimits's docblock documents, "TWO KEY SHAPES". */
    private const KEYED_BY_IP_ALONE = 'ip alone';

    private const KEYED_BY_IP_AND_CART = 'ip + cart identity';

    /**
     * The registry, spelled out: each limiter's config row, its key shape, its refusal
     * sentence, the routes that carry `throttle:<name>`, and the request this file uses
     * to spend one unit of its budget.
     *
     * This array IS the expectation the assertions below read, so a limiter added to
     * ApiRateLimits and forgotten here fails
     * test_the_registry_holds_exactly_the_limiters_this_file_tests — which is the
     * point of writing it down twice.
     *
     * @var array<string, array{config: string, key: string, refusal: string, routes: list<array{0: string, 1: string}>, inside: array{0: string, 1: string, 2: array<string, mixed>, 3: int}}>
     */
    private const LIMITERS = [
        ApiRateLimits::SHIPPING_QUOTE => [
            'config' => 'ratelimits.'.ApiRateLimits::SHIPPING_QUOTE,
            'key' => self::KEYED_BY_IP_AND_CART,
            'refusal' => 'shipping_quote.too_many_requests',
            'routes' => [['POST', 'api/shipping/quote']],
            'inside' => ['POST', 'api/shipping/quote', ['delivery_type' => 'street_address', 'country' => 'BG', 'settlement' => 'Sofia'], 422],
        ],

        ApiRateLimits::REGISTRATION => [
            'config' => 'ratelimits.'.ApiRateLimits::REGISTRATION,
            'key' => self::KEYED_BY_IP_ALONE,
            'refusal' => 'rate_limit.too_many_requests',
            'routes' => [['POST', 'api/account/register']],
            // An address the domain itself would refuse: the request is counted, the
            // endpoint answers 422, and no account row is written on the way.
            'inside' => ['POST', 'api/account/register', [
                'email' => 'not-an-address',
                'password' => 'a-long-enough-password',
                'password_confirmation' => 'a-long-enough-password',
            ], 422],
        ],

        ApiRateLimits::CHECKOUT => [
            'config' => 'ratelimits.'.ApiRateLimits::CHECKOUT,
            // IP alone: the cart half of an IP + cart key is the caller's to choose
            // with a fresh session cookie, and the owner's decision for checkout is
            // the per-IP limit (shipping-domain-design.md §9.1.8, "keyed by IP ONLY").
            'key' => self::KEYED_BY_IP_ALONE,
            'refusal' => 'rate_limit.too_many_requests',
            'routes' => [['POST', 'api/checkout']],
            // No cart_id: a 422 from the controller's own rules, before the
            // orchestrator is reached at all.
            'inside' => ['POST', 'api/checkout', [], 422],
        ],

        ApiRateLimits::ADDRESS => [
            'config' => 'ratelimits.'.ApiRateLimits::ADDRESS,
            // IP alone too, for the same reason: a public write of rows whose cart
            // half the caller chooses just as freely.
            'key' => self::KEYED_BY_IP_ALONE,
            'refusal' => 'rate_limit.too_many_requests',
            // Two routes, and this file spends the budget at the PUBLIC one:
            // PUT /api/addresses/{addressId} sits inside auth:customer, where
            // Authenticate outranks ThrottleRequests in the framework's middleware
            // priority — an unauthenticated request is a 401 that never reaches the
            // limiter and is therefore NOT counted. That is the route map's business,
            // not this test's: both routes carry one name, one budget and one key.
            'routes' => [['PUT', 'api/addresses/{addressId}'], ['POST', 'api/addresses']],
            'inside' => ['POST', 'api/addresses', [], 422],
        ],

        ApiRateLimits::PROMOTION => [
            'config' => 'ratelimits.'.ApiRateLimits::PROMOTION,
            'key' => self::KEYED_BY_IP_ALONE,
            'refusal' => 'rate_limit.too_many_requests',
            'routes' => [['PUT', 'api/cart/promotion']],
            // A well-formed code with no cart to apply it to: 404, and counted.
            'inside' => ['PUT', 'api/cart/promotion', ['code' => 'SAVE10'], 404],
        ],

        ApiRateLimits::CART_WRITE => [
            'config' => 'ratelimits.'.ApiRateLimits::CART_WRITE,
            // IP + cart identity: it counts work ON A CART, where a different cart really is
            // different work (a session's first write has no token yet and is counted under
            // the cart-less key, `none`).
            'key' => self::KEYED_BY_IP_AND_CART,
            'refusal' => 'rate_limit.too_many_requests',
            'routes' => [['POST', 'api/cart/lines'], ['PATCH', 'api/cart/lines/{variationId}'], ['DELETE', 'api/cart/lines/{variationId}']],
            // A variation that does not exist: the controller's own validation answers 422, and the request is counted.
            'inside' => ['POST', 'api/cart/lines', ['variation_id' => '999999999', 'quantity' => 1], 422],
        ],

        // ACC-1: the account endpoints, each per IP alone (the per-EMAIL hourly budgets are in the controllers and tested in AccountSecurityTest)
        ApiRateLimits::PASSWORD_FORGOT => [
            'config' => 'ratelimits.'.ApiRateLimits::PASSWORD_FORGOT,
            'key' => self::KEYED_BY_IP_ALONE,
            'refusal' => 'rate_limit.too_many_requests',
            'routes' => [['POST', 'api/account/password/forgot']],
            'inside' => ['POST', 'api/account/password/forgot', [], 422],
        ],

        ApiRateLimits::VERIFY_RESEND => [
            'config' => 'ratelimits.'.ApiRateLimits::VERIFY_RESEND,
            'key' => self::KEYED_BY_IP_ALONE,
            'refusal' => 'rate_limit.too_many_requests',
            'routes' => [['POST', 'api/account/verify/resend']],
            'inside' => ['POST', 'api/account/verify/resend', [], 422],
        ],

        // inside auth:customer (Authenticate outranks the throttle: an unauthenticated request is a 401 that is not counted): send() logs a customer in for this route
        ApiRateLimits::EMAIL_CHANGE => [
            'config' => 'ratelimits.'.ApiRateLimits::EMAIL_CHANGE,
            'key' => self::KEYED_BY_IP_ALONE,
            'refusal' => 'rate_limit.too_many_requests',
            'routes' => [['POST', 'api/account/email']],
            'inside' => ['POST', 'api/account/email', [], 422],
        ],

        // ACC-2: GET /api/account/orders and /{number}, inside auth:customer: keyed by IP + the logged-in account (send() logs a customer in); the visitor key has no account: `none`
        ApiRateLimits::ACCOUNT_READ => [
            'config' => 'ratelimits.'.ApiRateLimits::ACCOUNT_READ,
            'key' => self::KEYED_BY_IP_AND_CART,
            'refusal' => 'rate_limit.too_many_requests',
            // a GET route is also a HEAD route
            'routes' => [['GET', 'api/account/orders'], ['HEAD', 'api/account/orders'], ['GET', 'api/account/orders/{number}'], ['HEAD', 'api/account/orders/{number}']],
            'inside' => ['GET', 'api/account/orders', [], 200],
        ],

        // ACC-2b: PUT / DELETE /api/addresses/{addressId} and POST .../default, inside auth:customer: IP + the logged-in account (send() logs a customer in); an unknown id answers 404 after the limiter has counted
        ApiRateLimits::ACCOUNT_ADDRESS => [
            'config' => 'ratelimits.'.ApiRateLimits::ACCOUNT_ADDRESS,
            'key' => self::KEYED_BY_IP_AND_CART,
            'refusal' => 'rate_limit.too_many_requests',
            'routes' => [['PUT', 'api/addresses/{addressId}'], ['DELETE', 'api/addresses/{addressId}'], ['POST', 'api/addresses/{addressId}/default']],
            'inside' => ['POST', 'api/addresses/999999/default', [], 404],
        ],

        // the submits that spend a one-time secret or a password guess: verify, reset, confirm the new email, change the password (PUT, logged in)
        ApiRateLimits::ACCOUNT_TOKEN => [
            'config' => 'ratelimits.'.ApiRateLimits::ACCOUNT_TOKEN,
            'key' => self::KEYED_BY_IP_ALONE,
            'refusal' => 'rate_limit.too_many_requests',
            'routes' => [['POST', 'api/account/verify'], ['POST', 'api/account/password/reset'], ['POST', 'api/account/email/confirm'], ['PUT', 'api/account/password']],
            'inside' => ['POST', 'api/account/password/reset', [], 422],
        ],

        // COUR-2a: the checkout picker's two public reads, the IP alone; a request with no parameters is a 422 after the limiter has counted
        ApiRateLimits::PICKUP_POINTS => [
            'config' => 'ratelimits.'.ApiRateLimits::PICKUP_POINTS,
            'key' => self::KEYED_BY_IP_ALONE,
            'refusal' => 'rate_limit.too_many_requests',
            'routes' => [['GET', 'api/shipping/settlements'], ['HEAD', 'api/shipping/settlements'], ['GET', 'api/shipping/pickup-points'], ['HEAD', 'api/shipping/pickup-points'], ['GET', 'api/shipping/pickup-points/{carrier}/{ref}'], ['HEAD', 'api/shipping/pickup-points/{carrier}/{ref}'], ['GET', 'api/shipping/map'], ['HEAD', 'api/shipping/map']],
            'inside' => ['GET', 'api/shipping/settlements', [], 422],
        ],

        // SEC-4a.1: the checkout's «does this email have an account?», the IP alone (a fresh session is no fresh budget for a list walk); a visitor with
        // no cart gets the short 403 after the limiter has counted (the hourly ceiling is the controller's, tested in PromoAndGuestAttachTest)
        ApiRateLimits::CHECKOUT_EMAIL_CHECK => [
            'config' => 'ratelimits.'.ApiRateLimits::CHECKOUT_EMAIL_CHECK,
            'key' => self::KEYED_BY_IP_ALONE,
            'refusal' => 'rate_limit.too_many_requests',
            'routes' => [['POST', 'api/checkout/email-check']],
            'inside' => ['POST', 'api/checkout/email-check', ['email' => 'someone@example.com'], 403],
        ],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        // Every request in this file comes from one known address unless a test says
        // otherwise — the limiter keys on the IP, so the IP has to be a fact rather
        // than whatever the test runner happens to have.
        $this->withServerVariables(['REMOTE_ADDR' => self::THIS_IP]);

        // See account-domain-design.md §10: a guest's session — and with it the cart
        // token half of a limiter key — needs a recognized Referer to engage Sanctum's
        // stateful pipeline. ShippingQuoteEndpointTest's setUp does the same thing for
        // the same reason.
        $this->withHeader('Referer', 'http://localhost/');
    }

    // --- the registry ------------------------------------------------------------------------------------------------------

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function limiters(): array
    {
        $cases = [];

        foreach (self::LIMITERS as $name => $limiter) {
            $cases[$name] = [$name, $limiter];
        }

        return $cases;
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function ipAloneLimiters(): array
    {
        return array_filter(
            self::limiters(),
            static fn (array $case): bool => $case[1]['key'] === self::KEYED_BY_IP_ALONE,
        );
    }

    public function test_the_registry_holds_exactly_the_limiters_this_file_tests(): void
    {
        $expected = array_keys(self::LIMITERS);
        sort($expected);

        $registered = $this->registeredLimiterNames();
        sort($registered);

        $this->assertSame(
            $expected,
            $registered,
            'ApiRateLimits::register() defines exactly these named limiters, and nothing else in the application defines one',
        );
    }

    /**
     * One config row, one registered definition, only the routes that document the
     * limiter — plus the key shape its docblock promises.
     *
     * @param  array<string, mixed>  $limiter
     */
    #[DataProvider('limiters')]
    public function test_every_limiter_has_one_row_one_definition_and_only_the_routes_that_document_it(string $name, array $limiter): void
    {
        $row = $limiter['config'];

        // The row's own name is the limiter's name — ApiRateLimits reads its budget with
        // config('ratelimits.'.$name), so a row under any other key is a row nobody reads.
        $this->assertTrue(
            array_key_exists($name, config('ratelimits')),
            "config/ratelimits.php has a {$name} row ({$row})",
        );
        $this->assertNotNull(config($row), "the {$row} row resolves");
        $this->assertIsInt(config($row), "the {$row} row is a whole number of requests per minute");
        $this->assertGreaterThan(0, config($row), "the {$row} row is a budget, not zero or negative");

        $carrying = [];
        foreach (Route::getRoutes() as $route) {
            if (in_array('throttle:'.$name, $route->gatherMiddleware(), true)) {
                foreach ($route->methods() as $method) {
                    $carrying[] = [$method, $route->uri()];
                }
            }
        }

        $expected = $limiter['routes'];
        sort($carrying);
        sort($expected);

        $this->assertSame($expected, $carrying, "the {$name} limiter is on exactly the routes it documents, and no others");

        $key = $this->limitFor($name)->key;

        $this->assertIsString($key);
        $this->assertStringStartsWith($name.'|', $key, 'a limiter prefixes its key with its own name, so no two limiters share a bucket');
        $this->assertStringContainsString(self::THIS_IP, $key, 'the client IP is always half of the key');

        $segments = explode('|', $key);
        $this->assertCount(
            $limiter['key'] === self::KEYED_BY_IP_ALONE ? 2 : 3,
            $segments,
            "the {$name} limiter keys on ".$limiter['key'].' — see ApiRateLimits\'s own docblock, "TWO KEY SHAPES"',
        );

        if ($limiter['key'] === self::KEYED_BY_IP_AND_CART) {
            $this->assertSame('none', $segments[2], 'a visitor with no cart is the third identity');
        }
    }

    /**
     * @param  array<string, mixed>  $limiter
     */
    #[DataProvider('limiters')]
    public function test_a_damaged_budget_row_falls_back_to_the_default_in_the_class_rather_than_to_no_limit(string $name, array $limiter): void
    {
        foreach ([0, -5] as $damaged) {
            config([$limiter['config'] => $damaged]);

            $this->assertSame(
                ApiRateLimits::DEFAULT_PER_MINUTE,
                $this->limitFor($name)->maxAttempts,
                "a {$limiter['config']} of {$damaged} is not a budget — the class's own default applies, not no limit at all",
            );
        }

        config([$limiter['config'] => 7]);

        $this->assertSame(7, $this->limitFor($name)->maxAttempts, 'a healthy row is used exactly as written');
    }

    // --- what a budget does ------------------------------------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $limiter
     */
    #[DataProvider('limiters')]
    public function test_the_last_request_inside_a_budget_is_answered_and_the_next_one_is_refused_in_the_store_locale(string $name, array $limiter): void
    {
        config([$limiter['config'] => 2]);
        $this->storeLocale('bg');

        [$method, $uri, $body, $insideStatus] = $limiter['inside'];

        $first = $this->send($method, $uri, $body)->assertStatus($insideStatus);
        $this->assertSame('2', $first->headers->get('X-RateLimit-Limit'), 'the budget is reported on an answered request too, not only on the refusal');
        $this->assertSame('1', $first->headers->get('X-RateLimit-Remaining'));

        $this->send($method, $uri, $body)->assertStatus($insideStatus);

        $refused = $this->send($method, $uri, $body)->assertStatus(429);

        $this->assertSame('too_many_requests', $refused->json('reason'));
        $this->assertSame(__($limiter['refusal'], [], 'bg'), $refused->json('message'), "the {$name} refusal is translated in the store locale");
        $this->assertNotSame(__($limiter['refusal'], [], 'en'), $refused->json('message'), 'and it is not the English sentence');
        $this->assertNotNull($refused->headers->get('Retry-After'));
        $this->assertSame('2', $refused->headers->get('X-RateLimit-Limit'));
        $this->assertSame('0', $refused->headers->get('X-RateLimit-Remaining'));
    }

    /**
     * The four limiters keyed by the IP alone exist because in ALL of them the caller
     * gets to choose the other half of an IP + cart key — a fresh session cookie is a
     * fresh budget (ApiRateLimits's own docblock, "TWO KEY SHAPES"). This is that claim,
     * spent at every one of them (the provider takes the LIMITERS map's own four):
     * a new session does not reset the budget, and a second IP has its own.
     *
     * @param  array<string, mixed>  $limiter
     */
    #[DataProvider('ipAloneLimiters')]
    public function test_a_budget_keyed_by_the_ip_alone_is_not_reset_by_a_new_session_and_not_spent_by_another_ip(string $name, array $limiter): void
    {
        config([$limiter['config'] => 2]);

        [$method, $uri, $body, $insideStatus] = $limiter['inside'];

        $this->send($method, $uri, $body)->assertStatus($insideStatus);
        $this->send($method, $uri, $body)->assertStatus($insideStatus);

        // A brand-new session — a new cart token, a fresh cookie jar — is the cheapest
        // way a caller can try to choose their own budget, and it buys nothing here.
        $this->flushSession();
        $this->withSession(['cart_token' => 'a-brand-new-cart-'.Str::uuid()]);

        $this->send($method, $uri, $body)->assertStatus(429);

        // A different IP is a different visitor, and has its own budget.
        $this->withServerVariables(['REMOTE_ADDR' => self::OTHER_IP]);

        $this->send($method, $uri, $body)->assertStatus($insideStatus);
    }

    /**
     * The other half of the same argument: the ONE limiter keyed by the IP AND the cart
     * is shipping-quote, because its work is per cart — a quote prices one specific
     * cart's goods, so a rotated cart is a genuinely different quote, and the
     * convention's fairness argument (one shopper must not exhaust everyone behind the
     * same IP) applies to it unchanged. Request, budget and status come from the map
     * above, so this cannot drift from what the limiter is actually attached to.
     */
    public function test_a_budget_keyed_by_the_cart_gives_another_cart_and_a_cartless_visitor_their_own_budgets(): void
    {
        $limiter = self::LIMITERS[ApiRateLimits::SHIPPING_QUOTE];

        config([$limiter['config'] => 2]);

        // No cart of its own exists for any of these tokens, so the quote is refused
        // (422, an empty cart) whatever the limiter answers — the budget is what is
        // being spent here, not a price.
        [$method, $uri, $body, $insideStatus] = $limiter['inside'];

        $this->withSession(['cart_token' => 'cart-one']);
        $this->send($method, $uri, $body)->assertStatus($insideStatus);
        $this->send($method, $uri, $body)->assertStatus($insideStatus);
        $this->send($method, $uri, $body)->assertStatus(429);

        // The same visitor, a different cart: a genuinely different cart is a
        // genuinely different budget.
        $this->withSession(['cart_token' => 'cart-two']);
        $this->send($method, $uri, $body)->assertStatus($insideStatus);

        // A visitor with no cart at all is the third identity, and has one too.
        $this->flushSession();
        $this->send($method, $uri, $body)->assertStatus($insideStatus);

        // And the first cart, at its limit here, is not at its limit from another IP.
        $this->withServerVariables(['REMOTE_ADDR' => self::OTHER_IP]);
        $this->withSession(['cart_token' => 'cart-one']);
        $this->send($method, $uri, $body)->assertStatus($insideStatus);
    }

    // --- helpers -----------------------------------------------------------------------------------------------------------

    private function send(string $method, string $uri, array $body): TestResponse
    {
        if (in_array($uri, ['api/account/email', 'api/account/orders', 'api/addresses/999999/default'], true)) {
            // ACC-1: the one limited route that needs a logged-in customer to be counted at all
            $this->actingAs(\EasyCo\Account\Persistence\Eloquent\AccountModel::query()->first() ?? $this->makeCustomer(), 'customer');
        }

        return match ($method) {
            'PUT' => $this->putJson($uri, $body),
            'GET' => $this->getJson($uri),
            default => $this->postJson($uri, $body),
        };
    }

    /** The limit ApiRateLimits hands the middleware for a bare request. */
    private function limitFor(string $name): Limit
    {
        $limiter = RateLimiter::limiter($name);

        $this->assertNotNull($limiter, "the {$name} limiter is registered under its own name");

        // The same client address the test's own HTTP requests come from, so the key
        // read here is the key the requests below are counted under.
        return $limiter(Request::create('/api', 'GET', [], [], [], ['REMOTE_ADDR' => self::THIS_IP]));
    }

    /**
     * The names the framework's registry actually holds — read from the registry, so a
     * limiter defined anywhere else fails the test above rather than hiding inside it.
     *
     * @return list<string>
     */
    private function registeredLimiterNames(): array
    {
        $registry = app(LimiterRegistry::class);
        $limiters = (new ReflectionClass($registry))->getProperty('limiters');

        // P8d: `livewire` and `csp-report` are not API limiters: they live in App\Security\SecurityLimiters. ACC-4d: nor is `privacy-confirm` (an HTML storefront form, a no-store HTML 429), same place. COUR-3a.7: nor is `voucher-label` (the admin label link, per member of staff), same place
        // `filament:auth` is the one VENDOR limiter: Filament 5.12's panel registers it itself (FilamentServiceProvider, 6 per minute, for the
        // panel's own sign-in and account actions). It is allowed by its exact name, never by prefix: any other new limiter still fails the test.
        return array_values(array_diff(array_keys($limiters->getValue($registry)), ['livewire', 'csp-report', 'privacy-confirm', 'voucher-label', 'filament:auth']));
    }

    private function makeCustomer(): \EasyCo\Account\Persistence\Eloquent\AccountModel
    {
        $account = new \EasyCo\Account\Persistence\Eloquent\AccountModel(['email' => 'limits@example.com', 'password' => 'x']);
        $account->save();

        return $account;
    }

    private function storeLocale(string $locale): void
    {
        app(SiteSettingsRepository::class)->set('site.locale', $locale);
    }
}
