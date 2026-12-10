<?php

namespace App\Services\Exceptions;

use RuntimeException;

/**
 * SEC-2: a cart line can no longer be bought (PurchasableVariations said no: the
 * product was archived or made draft, the variation was retired or marked not
 * purchasable, or either was deleted) at the moment the cart is priced for checkout.
 *
 * Thrown by CartPricing in its UnpricedLines::REFUSE mode (checkout), inside the
 * checkout transaction and before any stock moves, so the transaction rolls back and
 * nothing is placed, no stock moves and no promotion is redeemed. CheckoutController
 * answers it with the existing retryable «your cart changed» refusal
 * (409 checkout_state_changed): the storefront reloads the cart, which shows the line
 * as «This item is no longer available».
 *
 * The message is technical (logs only); the customer never sees it.
 */
final class CartLineNotPurchasableException extends RuntimeException
{
    public function __construct(public readonly string $variationId)
    {
        parent::__construct("The cart line for variation \"{$variationId}\" can no longer be bought.");
    }
}
