<?php

namespace App\Services;

/** StockAdjuster::setIfUnchanged()'s answer: did the swap happen, and the quantity the stock has now (the new one, or the one found). */
final class StockSwap
{
    public function __construct(
        public readonly bool $swapped,
        public readonly int $current,
    ) {}
}
