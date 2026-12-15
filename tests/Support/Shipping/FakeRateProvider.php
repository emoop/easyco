<?php

namespace Tests\Support\Shipping;

use Closure;
use EasyCo\Shipping\Carrier\CallBudget;
use EasyCo\Shipping\Carrier\ShippingContext;
use EasyCo\Shipping\Contracts\ShippingRateProvider;

/** Fake providers for the resolver and guard tests: each runs the closure it was given, and records the budget it was handed. */
final class FakeRateProvider implements ShippingRateProvider
{
    public ?CallBudget $lastBudget = null;

    /** @param Closure(ShippingContext): array<int, mixed> $answer */
    public function __construct(private readonly Closure $answer) {}

    public function quote(ShippingContext $context, CallBudget $budget): array
    {
        $this->lastBudget = $budget;

        return ($this->answer)($context);
    }
}
