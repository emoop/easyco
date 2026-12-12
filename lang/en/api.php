<?php

/*
 * The storefront API's own short refusals that belong to no one domain (SEC-2, SEC-3). Answered in the STORE's
 * locale (App\Settings\StoreLocale), never echoing anything the request carried.
 *
 *  - item_not_available: adding to the cart or changing a quantity of a variation that cannot be bought now. ONE
 *    sentence for an id that does not exist and for one that is not on sale, so the two cannot be told apart.
 *  - session_required: a write that needs the visitor's cart (add to cart, shipping quote, checkout, login, register)
 *    arrived without a session (no frontend Origin/Referer, e.g. a script): 419, never a 500.
 *  - promotion_code_invalid (SEC-4a): applying a promo code that does not exist OR cannot be used now (inactive,
 *    expired, a limit reached, the spend…): ONE sentence and one status for all of them, so a code cannot be probed.
 */
return [
    'item_not_available' => 'This item is not available.',
    'session_required' => 'Your session has expired. Reload the page and try again.',
    'promotion_code_invalid' => 'This code is not valid.',
    // SEC-4a.1: POST /api/checkout/email-check from a signed-in customer or a visitor without a cart: no answer
    'email_check_refused' => 'Only a guest with items in the cart can check an email.',
    // VAL-1: PUT /api/variations/{id}/stock with expected_quantity, when the stock is no longer that number (409)
    'stock' => ['changed' => 'The stock is no longer the expected quantity. Read the current one and try again.'],
];
