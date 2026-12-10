<?php

/*
 * The storefront API's own short refusals that belong to no one domain (SEC-2, SEC-3). Answered in the STORE's
 * locale (App\Settings\StoreLocale), never echoing anything the request carried.
 *
 *  - item_not_available: adding to the cart or changing a quantity of a variation that cannot be bought now. ONE
 *    sentence for an id that does not exist and for one that is not on sale, so the two cannot be told apart.
 *  - session_required: a write that needs the visitor's cart (add to cart, shipping quote, checkout, login, register)
 *    arrived without a session (no frontend Origin/Referer, e.g. a script): 419, never a 500.
 */
return [
    'item_not_available' => 'This item is not available.',
    'session_required' => 'Your session has expired. Reload the page and try again.',
];
