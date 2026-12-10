<?php

namespace App\Http\Controllers\Api;

use App\Http\ApiRateLimits;
use App\Http\Controllers\Controller;
use App\Settings\StoreLocale;
use EasyCo\Account\Persistence\Eloquent\AccountModel;
use EasyCo\Cart\Contracts\CartRepository;
use EasyCo\Order\IdentityKeys;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;

/**
 * SEC-4a.1 (owner decision 2, reworked): `POST /api/checkout/email-check {email}` → `{"has_account": true|false}`. The checkout asks it once the GUEST
 * has typed an email (debounced, on change/blur), to show «Имате профил с този имейл. Влезте, за да виждате поръчката в профила си.» with «Вход» and
 * «Продължи като гост». Nothing is blocked by the answer.
 *
 * THE OWNER ACCEPTED that this tells whether an email has an account, with strict limits:
 *  - only a GUEST with a NON-EMPTY cart asks (a signed-in customer, or a visitor with no cart, gets one short 403 and no answer); `session.required`;
 *  - the named limiter `checkout-email-check` (ApiRateLimits): 5 a minute per IP ALONE, so a fresh session buys no fresh budget; and a ceiling of
 *    HOURLY_LIMIT an hour per IP, here (the shape the account endpoints use for their longer budgets); the same 429 body for both;
 *  - the email is normalised like IdentityKeys (trimmed, lower-cased); only a VERIFIED, not deleted account counts (the prompt's «Вход» works for it);
 *  - the lookup runs inside the account endpoints' Timebox, so the time of the answer does not depend on the email; the body is one boolean;
 *  - the email is never logged, never echoed, and never part of a limiter key.
 */
final class CheckoutEmailCheckController extends Controller
{
    use AccountApi;

    public const HOURLY_LIMIT = 30;

    public function __construct(
        private readonly CartRepository $carts,
        private readonly StoreLocale $storeLocale,
    ) {
    }

    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'string', 'max:255']]);

        if (Auth::guard('customer')->check() || ! $this->guestHasCart($request)) {
            return response()->json(['message' => trans('api.email_check_refused', [], $this->storeLocale->current())], 403);
        }

        $hourKey = ApiRateLimits::CHECKOUT_EMAIL_CHECK.'-hour|'.$request->ip();

        if (RateLimiter::tooManyAttempts($hourKey, self::HOURLY_LIMIT)) {
            return response()->json([
                'message' => trans('rate_limit.too_many_requests', [], $this->storeLocale->current()),
                'reason' => 'too_many_requests',
            ], 429, ['Retry-After' => (string) RateLimiter::availableIn($hourKey)]);
        }

        RateLimiter::hit($hourKey, 3600);

        $key = IdentityKeys::email($data['email']);

        $hasAccount = $this->timeboxed(static fn (): bool => $key !== null && AccountModel::query()
            ->where('email', $key)
            ->whereNotNull('email_verified_at')
            ->exists());

        return response()->json(['has_account' => $hasAccount]);
    }

    private function guestHasCart(Request $request): bool
    {
        $token = $request->session()->get('cart_token');

        if (! is_string($token) || $token === '') {
            return false;
        }

        $cart = $this->carts->findBySessionToken($token);

        return $cart !== null && ! $cart->isEmpty();
    }
}
