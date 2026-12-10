<?php

namespace App\Http\Middleware;

use App\Settings\StoreLocale;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * SEC-3 (review finding 7, CART-fix-1): a public API write that needs the visitor's session (the guest cart token, the
 * login) and arrived WITHOUT one is refused with a short JSON 419, never a 500 «Session store not set on request».
 *
 * The API routes get a session only through Sanctum's stateful pipeline (a request from the storefront's own
 * Origin/Referer, bootstrap/app.php). A script without those headers has none: the cart, checkout and login code read
 * `$request->session()`, which throws without one. This middleware runs FIRST on those routes and answers instead.
 *
 * It never starts a session and changes no cache header: a sessionless request stays sessionless (the P8 cacheable
 * routes are not touched; GET /api/cart answers an empty cart without a session on its own, CartController).
 */
final class RequireSession
{
    public function __construct(private readonly StoreLocale $storeLocale)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession()) {
            return response()->json(['message' => trans('api.session_required', [], $this->storeLocale->current())], 419);
        }

        return $next($request);
    }
}
