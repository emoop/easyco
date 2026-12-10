<?php

namespace App\Http;

use App\Settings\StoreLocale;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;

/**
 * THE ONE PLACE the public API's named rate limiters are defined (shipping stage
 * 3d part 2). This is the convention the checkout endpoints will reuse: define a
 * named limiter here, attach it to the route with `throttle:<name>`, set its budget
 * in config/ratelimits.php. (Before this there was only the login route's inline
 * `throttle:6,1`.)
 *
 * THE CONVENTION:
 *  - the key is "who is asking, about what": the client IP, plus the identity of
 *    the cart being worked on (the signed-in customer's id, else the guest session's
 *    cart token, else none) — so one shopper cannot exhaust everyone behind the same
 *    IP, and one IP cannot hammer many carts under one limit — which is
 *    shipping-quote's key; the four limiters whose caller must not be handed a fresh
 *    budget by a fresh cookie are keyed by the IP alone — "TWO KEY SHAPES" below says
 *    which, and why;
 *  - the key never contains the cart token itself (it is a secret) but a hash of it;
 *  - the refusal is a 429 `{message, reason: "too_many_requests"}`, the message
 *    translated in the STORE locale (the framework's own locale never applies it),
 *    and the standard Retry-After / X-RateLimit headers.
 *
 * THE FIVE LIMITERS (the third input-hardening pass added four):
 *  - shipping-quote — POST /api/shipping/quote (the original one);
 *  - registration   — POST /api/account/register;
 *  - checkout       — POST /api/checkout;
 *  - address        — POST /api/addresses, PUT /api/addresses/{addressId};
 *  - promotion      — PUT /api/cart/promotion.
 *
 * THE SIXTH, cart-write (storefront stage S3) — POST /api/cart/lines, PATCH and DELETE /api/cart/lines/{variationId}:
 * the storefront's add-to-cart, quantity change and remove. Keyed by the IP + the guest's session cart token when the
 * request has one, else by the IP alone (the "ip + cart identity" shape, `none` for a cart-less visitor): this limiter
 * counts WORK ON A CART, where a different cart really is different work, and one shopper behind a shared IP must not
 * exhaust everyone else's adding. The price of that shape is stated, not hidden: a client that throws its session away
 * between requests gets a fresh budget per cart, which is bounded by the sessions it can create (each one is a Set-Cookie
 * round trip through Sanctum, and the other limiters cap what a cart can do afterwards). A session's very first write has
 * no cart token yet, so it is counted under the cart-less key; a browser that keeps its session therefore gets at most the
 * budget + 1 answers a minute, and a client that rotates sessions stays in the cart-less bucket of its IP (30 a minute). Budget: 30 a minute
 * (config/ratelimits.php) — a person adding, changing and removing lines makes a handful of writes a minute; 30 leaves a
 * quick shopper untouched. GET /api/cart and the promotion routes are NOT under it (the promotion has its own limiter).
 *
 * Their budgets are rows in config/ratelimits.php — one row each, asserted by a test.
 *
 * TWO KEY SHAPES, DELIBERATELY — IP + cart identity, or the IP ALONE:
 * registration, checkout, address and promotion are keyed by the IP alone, and NOT
 * because their endpoints happen to be cart-less (registration is, the other three are
 * not): in all four the caller gets to CHOOSE the identity half of an IP + cart key — a
 * fresh session cookie hands them a fresh budget — so the cart half is not a ceiling
 * but an allowance the caller declines at will. A per-cart key is right for a limiter
 * counting work on a cart (a rotated cart is a genuinely different cart) and worthless
 * against the four attacks these four exist for: account spam, order spam, address rows
 * written for free, and a promo code — a SECRET — being guessed. None of the four may
 * be resettable at the price of a cookie, so all four pay the convention's own
 * documented price instead: a whole IP shares one budget — which is exactly what an
 * abuser sitting behind a NAT should be sharing — and the numbers (5, 10, 20 and 10 a
 * minute) leave a human, who does each of these once, untouched. The two order limiters
 * (checkout, address) carried the cart half until the follow-up to this pass: the
 * owner's own decision was IP-alone keying for checkout (shipping-domain-design.md
 * §9.1.8, "keyed by IP ONLY"), and address — a public write of rows, whose key half the
 * caller chooses just as freely — followed it for the same reason.
 * shipping-quote is the ONE limiter that keeps the IP + cart identity shape, and that
 * is the same argument read the other way: its work IS per cart — a quote prices one
 * specific cart's goods, so a rotated cart is a genuinely different quote — and the
 * convention's fairness argument (one shopper must not exhaust everyone behind one IP)
 * applies to it unchanged. What the shape can be made to cost is stated where it is
 * paid, not hidden: a client that rotates its cart token asks for more quotes than the
 * ceiling, which is the same free identity the four above refuse to sell.
 */
final class ApiRateLimits
{
    public const SHIPPING_QUOTE = 'shipping-quote';

    public const REGISTRATION = 'registration';

    public const CHECKOUT = 'checkout';

    public const ADDRESS = 'address';

    public const PROMOTION = 'promotion';

    public const CART_WRITE = 'cart-write';

    // ACC-1: the account endpoints (per IP alone): asking for a reset link, resending a verification, asking for an email change, and the endpoints that spend a one-time token / password guess
    public const PASSWORD_FORGOT = 'password-forgot';

    public const VERIFY_RESEND = 'verify-resend';

    public const EMAIL_CHANGE = 'email-change';

    public const ACCOUNT_TOKEN = 'account-token';

    // ACC-2: the two read endpoints of the customer's own orders; keyed by IP + the logged-in account (the cart-identity half of the key IS the account here)
    public const ACCOUNT_READ = 'account-read';

    // ACC-2b: PUT / DELETE /api/addresses/{addressId} and POST .../default: a customer managing her address book; IP + the logged-in account
    public const ACCOUNT_ADDRESS = 'account-address';

    // COUR-2a: GET /api/shipping/settlements and /api/shipping/pickup-points (the checkout picker's type-ahead); the IP alone: the answers are
    // the same for everyone and carry no cart (courier-integration-design.md 4.3)
    public const PICKUP_POINTS = 'pickup-points';

    // SEC-4a.1: POST /api/checkout/email-check (does this email have an account?): the IP ALONE, 5 a minute, so a fresh session is no fresh budget for
    // someone walking a list of addresses; CheckoutEmailCheckController adds its own ceiling of 30 an hour per IP (the shape the account endpoints use)
    public const CHECKOUT_EMAIL_CHECK = 'checkout-email-check';

    public const DEFAULT_PER_MINUTE = 30;

    /**
     * Each limiter's refusal message, keyed by the limiter's own name — and the list
     * of limiters itself: register() walks this map, so a limiter without a message
     * cannot exist and a message without a limiter cannot either. The value is a lang
     * key, translated in the store locale (lang/{en,bg}/rate_limit.php, or the
     * shipping quote's own group); the four public write endpoints share one sentence
     * on purpose — see that file's own comment.
     */
    private const REFUSALS = [
        self::SHIPPING_QUOTE => 'shipping_quote.too_many_requests',
        self::REGISTRATION => 'rate_limit.too_many_requests',
        self::CHECKOUT => 'rate_limit.too_many_requests',
        self::ADDRESS => 'rate_limit.too_many_requests',
        self::PROMOTION => 'rate_limit.too_many_requests',
        self::CART_WRITE => 'rate_limit.too_many_requests',
        self::PASSWORD_FORGOT => 'rate_limit.too_many_requests',
        self::VERIFY_RESEND => 'rate_limit.too_many_requests',
        self::EMAIL_CHANGE => 'rate_limit.too_many_requests',
        self::ACCOUNT_TOKEN => 'rate_limit.too_many_requests',
        self::ACCOUNT_READ => 'rate_limit.too_many_requests',
        self::ACCOUNT_ADDRESS => 'rate_limit.too_many_requests',
        self::PICKUP_POINTS => 'rate_limit.too_many_requests',
        self::CHECKOUT_EMAIL_CHECK => 'rate_limit.too_many_requests',
    ];

    /** The limiters keyed by the IP alone — see this class's own docblock, "TWO KEY SHAPES". */
    private const KEYED_BY_IP_ALONE = [self::REGISTRATION, self::CHECKOUT, self::ADDRESS, self::PROMOTION, self::PASSWORD_FORGOT, self::VERIFY_RESEND, self::EMAIL_CHANGE, self::ACCOUNT_TOKEN, self::PICKUP_POINTS, self::CHECKOUT_EMAIL_CHECK];

    public static function register(): void
    {
        foreach (array_keys(self::REFUSALS) as $name) {
            RateLimiter::for($name, fn (Request $request): Limit => self::limit($request, $name));
        }
    }

    private static function limit(Request $request, string $name): Limit
    {
        $perMinute = (int) config('ratelimits.'.$name, self::DEFAULT_PER_MINUTE);
        $perMinute = $perMinute > 0 ? $perMinute : self::DEFAULT_PER_MINUTE;

        return Limit::perMinute($perMinute)
            ->by(self::key($request, $name))
            ->response(static function (Request $request, array $headers) use ($name) {
                return response()->json([
                    'message' => __(self::REFUSALS[$name], [], app(StoreLocale::class)->current()),
                    'reason' => 'too_many_requests',
                ], 429, $headers);
            });
    }

    private static function key(Request $request, string $name): string
    {
        if (in_array($name, self::KEYED_BY_IP_ALONE, true)) {
            return $name.'|'.$request->ip();
        }

        return $name.'|'.$request->ip().'|'.self::cartIdentity($request);
    }

    private static function cartIdentity(Request $request): string
    {
        if (Auth::guard('customer')->check()) {
            return 'customer:'.Auth::guard('customer')->id();
        }

        $token = $request->hasSession() ? $request->session()->get('cart_token') : null;

        return $token !== null ? 'guest:'.hash('sha256', (string) $token) : 'none';
    }
}
