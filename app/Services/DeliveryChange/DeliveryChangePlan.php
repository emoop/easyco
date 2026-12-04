<?php

namespace App\Services\DeliveryChange;

use App\Services\MethodQuote;
use EasyCo\Pricing\Money;

/** What a request would do to the money, worked out before any lock (a carrier is never called under one). */
final readonly class DeliveryChangePlan
{
    public function __construct(
        public Money $shipping,
        public Money $total,
        // The offered method the price and the method facts come from; null = the order's own method and price are kept.
        public ?MethodQuote $quote,
        // What would be charged without a manual price; null = no manual price, `shipping` is it.
        public ?Money $computed = null,
        // «Преизчисли цената»: `shipping` is today's price of the order's own method.
        public bool $recalculated = false,
    ) {}

    public function isOverride(): bool
    {
        return $this->computed !== null;
    }
}
