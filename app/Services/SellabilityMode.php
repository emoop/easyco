<?php

namespace App\Services;

/** VAL-4a.2: who is asking `SellabilityPolicy` («can this variation be sold / does it count»). */
enum SellabilityMode
{
    /**
     * The cart, the cart's pricing, the shipping quote and checkout: what a customer can buy. The variation is one the product page shows (so `is_visible = 0` of a VARIABLE product
     * is not sold) and is purchasable. `catalog_visibility` is NOT asked: a hidden product is sold by a direct link (owner decision B-2).
     */
    case CART;

    /**
     * What COUNTS on a card, the product page, the listings and their filters: the «from» price, the sort price, availability, the size list and the in-stock filters. The same variations
     * CART accepts, so the shop never prices or offers what the cart refuses.
     */
    case CATALOG;

    /** The admin order editor (add a product, raise a quantity): a phone order may take a variation the page does not list, so `is_visible` is not asked. */
    case ADMIN;
}
