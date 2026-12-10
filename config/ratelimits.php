<?php

/*
 * Requests per minute of the named API rate limiters (App\Http\ApiRateLimits, the
 * ONE place they are defined). Overridable per environment; a value that is not a
 * positive integer falls back to the default in code.
 *
 * EVERY named limiter must have a row here — a test asserts it (the code's own
 * fallback, 30/min, is a safety net for a damaged config file, never a budget
 * anyone should rely on). The four added in the third input-hardening pass are
 * ceilings on abuse, not rates a person needs: registering is one POST per new
 * account, placing an order is one POST per order, and an address write or a
 * promo-code attempt is a one-off per shopper.
 */
return [
    'shipping-quote' => (int) env('RATE_LIMIT_SHIPPING_QUOTE', 30),

    // Creating accounts: five a minute from one IP is already a scripted
    // registration campaign; a human needs one.
    'registration' => (int) env('RATE_LIMIT_REGISTRATION', 5),

    // Placing an order (guest or signed in): the most expensive write the
    // storefront has, and a shopper places one — a session's retries and
    // failed card attempts stay well under ten.
    'checkout' => (int) env('RATE_LIMIT_CHECKOUT', 10),

    // Address writes (the address a guest checks out with, a customer's own
    // saved address): bursty but harmless, so the loosest of the four — still
    // capped, because it is an authenticated-less POST that writes rows.
    'address' => (int) env('RATE_LIMIT_ADDRESS', 20),

    // Applying a promo code — a secret the caller is guessing. Ten a minute
    // leaves room for typos and caps guessing at 600 an hour per IP.
    'promotion' => (int) env('RATE_LIMIT_PROMOTION', 10),

    // POST /api/cart/lines and PATCH|DELETE /api/cart/lines/{variationId}: the storefront's add, change-quantity and remove.
    // 30 a minute, ONE shared budget: a shopper makes a handful of line writes a minute, so 30 never touches a person and
    // still caps a script (the key is IP + the session's cart token, see App\Http\ApiRateLimits).
    'cart-write' => (int) env('RATE_LIMIT_CART_WRITE', 30),

    // ACC-1: the account endpoints, each per IP alone. Asking for a reset link / a new verification / an email change: five a minute is a person with typos;
    // the per-EMAIL budget (3 an hour) is in the controllers. `account-token`: verify, reset, confirm-email and change-password submits (one-time secrets and password guesses): ten a minute.
    'password-forgot' => (int) env('RATE_LIMIT_PASSWORD_FORGOT', 5),
    'verify-resend' => (int) env('RATE_LIMIT_VERIFY_RESEND', 5),
    'email-change' => (int) env('RATE_LIMIT_EMAIL_CHANGE', 5),
    'account-token' => (int) env('RATE_LIMIT_ACCOUNT_TOKEN', 10),

    // ACC-2: GET /api/account/orders and /api/account/orders/{number}: a customer browsing her orders; 60 a minute per IP + account.
    'account-read' => (int) env('RATE_LIMIT_ACCOUNT_READ', 60),

    // ACC-2b: PUT/DELETE /api/addresses/{id} and POST /api/addresses/{id}/default: a customer tidying her address book; 30 a minute per IP + account.
    'account-address' => (int) env('RATE_LIMIT_ACCOUNT_ADDRESS', 30),

    // COUR-2a: the checkout picker's two public reads (per IP)
    'pickup-points' => (int) env('RATE_LIMIT_PICKUP_POINTS', 60),

    // SEC-4a.1: the checkout's «does this email have an account?» (per IP alone). A guest types one or two addresses; five a minute caps a list walk at
    // 300 an hour, and the controller's own ceiling (30 an hour per IP) caps it at 720 a day.
    'checkout-email-check' => (int) env('RATE_LIMIT_CHECKOUT_EMAIL_CHECK', 5),
];

