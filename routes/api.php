<?php

use App\Http\ApiRateLimits;
use App\Http\Controllers\Api\AccountEmailController;
use App\Http\Controllers\Api\AccountOrderController;
use App\Http\Controllers\Api\AccountPasswordController;
use App\Http\Controllers\Api\AccountRegistrationController;
use App\Http\Controllers\Api\AccountSessionController;
use App\Http\Controllers\Api\AccountVerificationController;
use App\Http\Controllers\Api\AddressController;
use App\Http\Controllers\Api\AttributeDefinitionController;
use App\Http\Controllers\Api\AttributeValueController;
use App\Http\Controllers\Api\BrandController;
use App\Http\Controllers\Api\CartController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\CheckoutController;
use App\Http\Controllers\Api\MediaController;
use App\Http\Controllers\Api\ProductCategoryController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\ProductMediaController;
use App\Http\Controllers\Api\ProductTagController;
use App\Http\Controllers\Api\PromotionController;
use App\Http\Controllers\Api\PromotionScopeController;
use App\Http\Controllers\Api\PickupPointController;
use App\Http\Controllers\Api\ShippingQuoteController;
use App\Http\Controllers\Api\StockLevelController;
use App\Http\Controllers\Api\TagController;
use App\Http\Controllers\Api\VariableProductController;
use App\Http\Controllers\Api\VariationController;
use App\Http\Controllers\Api\VariationMediaController;
use App\Http\Middleware\AccountApiNoStore;
use App\Http\Middleware\EnsureAccountSessionIsCurrent;
use Illuminate\Support\Facades\Route;

// The public WRITE endpoints of the storefront carry a named limiter from
// App\Http\ApiRateLimits (the ONE place they are defined): registration and
// applying a promo code by IP alone, checkout and address writes by IP + cart
// — the reason each key is shaped the way it is, and each budget, is in that
// class's own docblock / config/ratelimits.php. The login route below keeps
// its older inline `throttle:6,1` on purpose: it predates the convention, and
// replacing it is a separate decision about credential-stuffing budgets.
Route::post('/account/register', [AccountRegistrationController::class, 'store'])
    ->middleware(['session.required', EnsureAccountSessionIsCurrent::class.':soft', 'cart.cookie:passive', 'throttle:'.ApiRateLimits::REGISTRATION]);
Route::post('/account/login', [AccountSessionController::class, 'store'])
    ->middleware(['session.required', EnsureAccountSessionIsCurrent::class.':soft', 'cart.cookie:passive', 'throttle:6,1']);

// ACC-1: the public account endpoints. None of them says whether an address has an account (account-security.md): the same answer, inside a Timebox.
Route::post('/account/verify', [AccountVerificationController::class, 'verify'])
    ->middleware('throttle:'.ApiRateLimits::ACCOUNT_TOKEN);
Route::post('/account/verify/resend', [AccountVerificationController::class, 'resend'])
    ->middleware('throttle:'.ApiRateLimits::VERIFY_RESEND);
Route::post('/account/password/forgot', [AccountPasswordController::class, 'forgot'])
    ->middleware('throttle:'.ApiRateLimits::PASSWORD_FORGOT);
Route::post('/account/password/reset', [AccountPasswordController::class, 'reset'])
    ->middleware('throttle:'.ApiRateLimits::ACCOUNT_TOKEN);
Route::post('/account/email/confirm', [AccountEmailController::class, 'confirm'])
    ->middleware('throttle:'.ApiRateLimits::ACCOUNT_TOKEN);

// ACC-1: EnsureAccountSessionIsCurrent logs a session out when the account's session version moved (a password reset / change, an email change): strict here (a 401).
// ACC-2: every route OUTSIDE this group that reads the customer guard (register/login, the public address write, the cart, checkout, the shipping quote) carries the SOFT mode
// (`:soft`, always FIRST: cart.cookie and the limiters read the guard): a stale session is logged out and the request goes on as a GUEST.
Route::middleware(['auth:customer', EnsureAccountSessionIsCurrent::class, AccountApiNoStore::class])->group(function () {
    Route::post('/account/logout', [AccountSessionController::class, 'destroy']);
    Route::get('/account/me', [AccountSessionController::class, 'show']);
    // ACC-2: the customer's own orders
    Route::get('/account/orders', [AccountOrderController::class, 'index'])
        ->middleware('throttle:'.ApiRateLimits::ACCOUNT_READ);
    Route::get('/account/orders/{number}', [AccountOrderController::class, 'show'])
        ->where('number', '[0-9]+')
        ->middleware('throttle:'.ApiRateLimits::ACCOUNT_READ);
    Route::put('/account/password', [AccountPasswordController::class, 'change'])
        ->middleware('throttle:'.ApiRateLimits::ACCOUNT_TOKEN);
    Route::post('/account/email', [AccountEmailController::class, 'store'])
        ->middleware('throttle:'.ApiRateLimits::EMAIL_CHANGE);
    Route::get('/addresses', [AddressController::class, 'index']);
    Route::put('/addresses/{addressId}', [AddressController::class, 'update'])
        ->middleware(['throttle:'.ApiRateLimits::ADDRESS, 'throttle:'.ApiRateLimits::ACCOUNT_ADDRESS]);
    // ACC-2b: delete and default address; the IP-keyed `address` limiter stays on the public/PUT routes, these answer to the per-account one
    Route::delete('/addresses/{addressId}', [AddressController::class, 'destroy'])
        ->middleware('throttle:'.ApiRateLimits::ACCOUNT_ADDRESS);
    Route::post('/addresses/{addressId}/default', [AddressController::class, 'setDefault'])
        ->middleware('throttle:'.ApiRateLimits::ACCOUNT_ADDRESS);
});

Route::post('/addresses', [AddressController::class, 'store'])
    ->middleware([EnsureAccountSessionIsCurrent::class.':soft', 'throttle:'.ApiRateLimits::ADDRESS]);

// `cart.cookie` (PersistGuestCartToken) restores a guest's cart token from the long-lived cart cookie; it comes BEFORE any
// throttle, whose key reads that token.
Route::get('/cart', [CartController::class, 'index'])
    ->middleware([EnsureAccountSessionIsCurrent::class.':soft', 'cart.cookie:read']);
Route::post('/cart/lines', [CartController::class, 'store'])
    ->middleware(['session.required', EnsureAccountSessionIsCurrent::class.':soft', 'cart.cookie:write', 'throttle:'.ApiRateLimits::CART_WRITE]);
Route::patch('/cart/lines/{variationId}', [CartController::class, 'update'])
    ->middleware(['session.required', EnsureAccountSessionIsCurrent::class.':soft', 'cart.cookie:write', 'throttle:'.ApiRateLimits::CART_WRITE]);
Route::delete('/cart/lines/{variationId}', [CartController::class, 'destroy'])
    ->middleware(['session.required', EnsureAccountSessionIsCurrent::class.':soft', 'cart.cookie:write', 'throttle:'.ApiRateLimits::CART_WRITE]);
Route::put('/cart/promotion', [CartController::class, 'applyPromotion'])
    ->middleware(['session.required', EnsureAccountSessionIsCurrent::class.':soft', 'cart.cookie:write', 'throttle:'.ApiRateLimits::PROMOTION]);
Route::delete('/cart/promotion', [CartController::class, 'removePromotion'])
    ->middleware(['session.required', EnsureAccountSessionIsCurrent::class.':soft', 'cart.cookie:write']);

// Checkout is available to guests AND logged-in customers, so it must
// NOT go inside the auth:customer group above.
// SEC-4a.1: does the email a guest typed at checkout have an account? (CheckoutEmailCheckController: guests with a non-empty cart only, the IP-alone limiter
// and an hourly ceiling, a Timebox, the email never logged). `cart.cookie:read` restores the guest's cart token from the cookie first.
Route::post('/checkout/email-check', \App\Http\Controllers\Api\CheckoutEmailCheckController::class)
    ->middleware(['session.required', EnsureAccountSessionIsCurrent::class.':soft', 'cart.cookie:read', 'throttle:'.ApiRateLimits::CHECKOUT_EMAIL_CHECK]);
Route::post('/checkout', [CheckoutController::class, 'store'])
    ->middleware(['session.required', EnsureAccountSessionIsCurrent::class.':soft', 'cart.cookie:passive', 'throttle:'.ApiRateLimits::CHECKOUT]);

// The shipping quote is public too (guests choose delivery before they have an
// account), and throttled by the central named limiter (App\Http\ApiRateLimits).
Route::post('/shipping/quote', [ShippingQuoteController::class, 'store'])
    ->middleware(['session.required', EnsureAccountSessionIsCurrent::class.':soft', 'cart.cookie:passive', 'throttle:'.ApiRateLimits::SHIPPING_QUOTE]);

// COUR-2a: the checkout picker's two reads of OUR OWN pickup-point tables (no courier is called, no session, the same for everyone).
// Registered like POST /shipping/quote: outside every auth group, with the SOFT session check first (a stale customer session is dropped and the request goes on as a
// GUEST, never a 401), then their own limiter. No `cart.cookie`: these answers are `public, max-age=300` and must never carry a Set-Cookie.
Route::get('/shipping/settlements', [PickupPointController::class, 'settlements'])
    ->middleware([EnsureAccountSessionIsCurrent::class.':soft', 'throttle:'.ApiRateLimits::PICKUP_POINTS]);
Route::get('/shipping/pickup-points', [PickupPointController::class, 'points'])
    ->middleware([EnsureAccountSessionIsCurrent::class.':soft', 'throttle:'.ApiRateLimits::PICKUP_POINTS]);
// COUR-2b: the courier-map reads, same shape: one point by the courier's reference, and the map's address (asked on the button press only).
Route::get('/shipping/pickup-points/{carrier}/{ref}', [PickupPointController::class, 'point'])
    ->middleware([EnsureAccountSessionIsCurrent::class.':soft', 'throttle:'.ApiRateLimits::PICKUP_POINTS]);
Route::get('/shipping/map', [PickupPointController::class, 'map'])
    ->middleware([EnsureAccountSessionIsCurrent::class.':soft', 'throttle:'.ApiRateLimits::PICKUP_POINTS]);

// ─────────────────────────────────────────────────────────────────
// Merchant surface — everything below requires auth:staff plus a
// declared staff.can:* permission on every route. See
// staff-access-domain-design.md §1/§5.
// tests/Feature/MerchantRoutesRequirePermissionTest.php audits this
// at the route-table level: a route added below without both
// requirements fails that test — deliberately, per §5 rule 1.
// ─────────────────────────────────────────────────────────────────
Route::middleware('auth:staff')->group(function () {
    Route::post('/products', [ProductController::class, 'store'])
        ->middleware('staff.can:product_manage');
    Route::post('/products/variable', [VariableProductController::class, 'store'])
        ->middleware('staff.can:product_manage');
    Route::put('/products/{productId}/brand', [ProductController::class, 'updateBrand'])
        ->middleware('staff.can:product_manage');
    Route::post('/products/{productId}/media', [ProductMediaController::class, 'store'])
        ->middleware('staff.can:product_manage');
    Route::get('/products/{productId}/media', [ProductMediaController::class, 'index'])
        ->middleware('staff.can:product_view');
    Route::put('/products/{productId}/media/order', [ProductMediaController::class, 'reorder'])
        ->middleware('staff.can:product_manage');
    Route::delete('/products/{productId}/media/{productMediaId}', [ProductMediaController::class, 'destroy'])
        ->middleware('staff.can:product_manage');

    Route::post('/products/{productId}/categories', [ProductCategoryController::class, 'store'])
        ->middleware('staff.can:product_manage');
    Route::get('/products/{productId}/categories', [ProductCategoryController::class, 'index'])
        ->middleware('staff.can:product_view');
    Route::delete('/products/{productId}/categories/{categoryId}', [ProductCategoryController::class, 'destroy'])
        ->middleware('staff.can:product_manage');

    Route::post('/products/{productId}/tags', [ProductTagController::class, 'store'])
        ->middleware('staff.can:product_manage');
    Route::get('/products/{productId}/tags', [ProductTagController::class, 'index'])
        ->middleware('staff.can:product_view');
    Route::delete('/products/{productId}/tags/{tagId}', [ProductTagController::class, 'destroy'])
        ->middleware('staff.can:product_manage');

    Route::post('/variations/{variationId}/media', [VariationMediaController::class, 'store'])
        ->middleware('staff.can:product_manage');
    Route::get('/variations/{variationId}/media', [VariationMediaController::class, 'index'])
        ->middleware('staff.can:product_view');
    Route::put('/variations/{variationId}/media/order', [VariationMediaController::class, 'reorder'])
        ->middleware('staff.can:product_manage');
    Route::delete('/variations/{variationId}/media/{variationMediaId}', [VariationMediaController::class, 'destroy'])
        ->middleware('staff.can:product_manage');

    // No dedicated stock/inventory permission exists in the current
    // Permission vocabulary (§3) — stock is treated as part of product
    // management until/unless a dedicated permission is introduced.
    // Flagged for the domain owner; not this task's call to add one.
    Route::get('/variations/{variationId}/stock', [StockLevelController::class, 'show'])
        ->middleware('staff.can:product_view');
    Route::put('/variations/{variationId}/stock', [StockLevelController::class, 'update'])
        ->middleware('staff.can:product_manage');

    // POST .../restore (a state transition on a sub-resource), matching
    // this file's own nested-action precedent (POST .../media,
    // PUT .../stock) — deliberately NOT a PATCH /variations/{id} with a
    // status field, which would open a GENERAL status mutator with its
    // own guardrails and its own review; not this task. Gated by
    // product_manage since it's a write — see
    // MerchantRoutesRequirePermissionTest, which audits this
    // automatically.
    Route::post('/variations/{variationId}/restore', [VariationController::class, 'restore'])
        ->middleware('staff.can:product_manage');

    Route::post('/media', [MediaController::class, 'store'])
        ->middleware('staff.can:product_manage');

    Route::post('/attribute-definitions', [AttributeDefinitionController::class, 'store'])
        ->middleware('staff.can:taxonomy_manage');
    // Read access deliberately broadened to product_view rather than
    // taxonomy_manage: a Product Entry staff member (product_view +
    // product_manage only, no taxonomy_manage) must still be able to
    // list attribute definitions/values while building a variable
    // product — that is the entire reason that role exists. Flagged
    // for the domain owner as an explicit architectural call, not an
    // oversight.
    Route::get('/attribute-definitions', [AttributeDefinitionController::class, 'index'])
        ->middleware('staff.can:product_view');
    Route::get('/attribute-definitions/{id}/values', [AttributeValueController::class, 'index'])
        ->middleware('staff.can:product_view');
    Route::post('/attribute-values', [AttributeValueController::class, 'store'])
        ->middleware('staff.can:taxonomy_manage');

    Route::post('/brands', [BrandController::class, 'store'])
        ->middleware('staff.can:taxonomy_manage');
    Route::get('/brands', [BrandController::class, 'index'])
        ->middleware('staff.can:product_view');

    Route::post('/categories', [CategoryController::class, 'store'])
        ->middleware('staff.can:taxonomy_manage');
    Route::get('/categories', [CategoryController::class, 'index'])
        ->middleware('staff.can:product_view');

    Route::post('/tags', [TagController::class, 'store'])
        ->middleware('staff.can:taxonomy_manage');
    Route::get('/tags', [TagController::class, 'index'])
        ->middleware('staff.can:product_view');

    // No promotion_view permission exists in the current vocabulary —
    // GET is gated identically to mutation. Real, visible consequence:
    // Manager (no promotion_manage per §4.1) cannot browse promotions
    // at all under this scheme. Not fixed here — inventing a new
    // permission is out of scope for this task. Flagged for the
    // domain owner.
    Route::post('/promotions', [PromotionController::class, 'store'])
        ->middleware('staff.can:promotion_manage');
    Route::get('/promotions', [PromotionController::class, 'index'])
        ->middleware('staff.can:promotion_manage');
    Route::post('/promotions/{promotionId}/scopes', [PromotionScopeController::class, 'store'])
        ->middleware('staff.can:promotion_manage');
    Route::get('/promotions/{promotionId}/scopes', [PromotionScopeController::class, 'index'])
        ->middleware('staff.can:promotion_manage');
    Route::delete('/promotions/{promotionId}/scopes/{scopeId}', [PromotionScopeController::class, 'destroy'])
        ->middleware('staff.can:promotion_manage');
});
